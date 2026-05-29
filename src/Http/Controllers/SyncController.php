<?php

namespace MarceliTo\LaravelSync\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Spatie\DbDumper\Compressors\GzipCompressor;
use Spatie\DbDumper\Databases\MySql;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SyncController extends Controller
{
    /**
     * Dump the configured database and stream it back gzipped.
     *
     * GET /_sync/database
     */
    public function database(Request $request): StreamedResponse
    {
        set_time_limit(0);

        $config = $this->databaseConfig();

        $dumper = MySql::create()
            ->setHost($config['host'] ?? '127.0.0.1')
            ->setPort((int) ($config['port'] ?? 3306))
            ->setDbName($config['database'])
            ->setUserName((string) ($config['username'] ?? ''))
            ->setPassword((string) ($config['password'] ?? ''))
            ->useCompressor(new GzipCompressor());

        if (! empty($config['unix_socket'])) {
            $dumper->setSocket($config['unix_socket']);
        }

        // Dump to a temp file first so a failure surfaces as a clean HTTP
        // error instead of a truncated stream.
        $tempFile = tempnam(sys_get_temp_dir(), 'laravel-sync-db-') . '.sql.gz';

        try {
            $dumper->dumpToFile($tempFile);
        } catch (\Throwable $e) {
            @unlink($tempFile);
            abort(500, 'Database dump failed: ' . $e->getMessage());
        }

        return new StreamedResponse(function () use ($tempFile) {
            $fp = fopen($tempFile, 'rb');

            if ($fp) {
                while (! feof($fp)) {
                    echo fread($fp, 2 * 1024 * 1024);
                    flush();
                }

                fclose($fp);
            }

            @unlink($tempFile);
        }, 200, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => 'attachment; filename="database.sql.gz"',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Return a manifest of files with their sizes and hashes.
     *
     * GET /_sync/manifest?paths=assets
     */
    public function manifest(Request $request): array
    {
        $requestedPaths = $request->query('paths', '');
        $keys = array_filter(array_map('trim', explode(',', (string) $requestedPaths)));

        $configuredPaths = config('laravel-sync.paths', []);
        $manifest = [];

        foreach ($keys as $key) {
            if (isset($configuredPaths[$key])) {
                $fullPath = base_path($configuredPaths[$key]);

                if (is_dir($fullPath)) {
                    $manifest[$key] = $this->buildManifest($fullPath);
                }
            }
        }

        return $manifest;
    }

    /**
     * Stream a tar.gz of a full path.
     *
     * GET /_sync/archive?path=assets
     */
    public function archive(Request $request): StreamedResponse
    {
        set_time_limit(0);

        $key = $request->query('path', '');
        $configuredPaths = config('laravel-sync.paths', []);

        if (empty($key) || ! isset($configuredPaths[$key])) {
            abort(400, 'Invalid path key.');
        }

        $fullPath = realpath(base_path($configuredPaths[$key]));

        if (! $fullPath || ! is_dir($fullPath)) {
            abort(404, 'Path not found.');
        }

        return new StreamedResponse(function () use ($fullPath) {
            $cmd = sprintf('tar czf - -C %s .', escapeshellarg($fullPath));
            $process = popen($cmd, 'r');

            if ($process) {
                while (! feof($process)) {
                    echo fread($process, 2 * 1024 * 1024);
                    flush();
                }

                pclose($process);
            }
        }, 200, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => "attachment; filename=\"{$key}.tar.gz\"",
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Stream a tar.gz of specific files only (for delta sync).
     *
     * POST /_sync/archive-partial
     * Body: { "path": "assets", "files": ["images/photo.jpg", "documents/file.pdf"] }
     */
    public function archivePartial(Request $request): StreamedResponse
    {
        set_time_limit(0);

        $key = $request->input('path', '');
        $files = $request->input('files', []);
        $configuredPaths = config('laravel-sync.paths', []);

        if (empty($key) || ! isset($configuredPaths[$key])) {
            abort(400, 'Invalid path key.');
        }

        if (empty($files)) {
            abort(400, 'No files specified.');
        }

        $fullPath = realpath(base_path($configuredPaths[$key]));

        if (! $fullPath || ! is_dir($fullPath)) {
            abort(404, 'Path not found.');
        }

        // Validate all files exist and are within the base path
        $validFiles = [];

        foreach ($files as $file) {
            $filePath = realpath($fullPath . '/' . $file);

            if ($filePath && str_starts_with($filePath, $fullPath) && is_file($filePath)) {
                $validFiles[] = $file;
            }
        }

        if (empty($validFiles)) {
            abort(404, 'No valid files found.');
        }

        return new StreamedResponse(function () use ($fullPath, $validFiles) {
            // Write file list to temp file for tar --files-from
            $listFile = tempnam(sys_get_temp_dir(), 'laravel-sync-list-');
            file_put_contents($listFile, implode("\n", $validFiles));

            $cmd = sprintf(
                'tar czf - -C %s --files-from %s',
                escapeshellarg($fullPath),
                escapeshellarg($listFile)
            );

            $process = popen($cmd, 'r');

            if ($process) {
                while (! feof($process)) {
                    echo fread($process, 2 * 1024 * 1024);
                    flush();
                }

                pclose($process);
            }

            @unlink($listFile);
        }, 200, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => "attachment; filename=\"{$key}-partial.tar.gz\"",
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Resolve the MySQL connection config to dump, aborting if it is missing
     * or not a MySQL driver.
     */
    private function databaseConfig(): array
    {
        $connection = config('laravel-sync.connection') ?: config('database.default');
        $config = config("database.connections.{$connection}");

        if (! $config) {
            abort(500, "Database connection [{$connection}] is not configured.");
        }

        if (($config['driver'] ?? null) !== 'mysql') {
            abort(400, 'Only MySQL / MariaDB connections are supported.');
        }

        return $config;
    }

    private function buildManifest(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relativePath = substr($file->getPathname(), strlen($directory) + 1);
                $files[$relativePath] = [
                    'size' => $file->getSize(),
                    'hash' => md5_file($file->getPathname()),
                ];
            }
        }

        return $files;
    }
}
