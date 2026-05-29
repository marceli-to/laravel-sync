<?php

namespace MarceliTo\LaravelSync\Console;

use Illuminate\Console\Command;

class PullCommand extends Command
{
    protected $signature = 'sync:pull
        {--only= : Pull only specific targets (comma-separated: database,assets)}
        {--dry-run : Show what would be synced without making changes}
        {--force : Skip confirmation prompts}
        {--full : Force a full asset sync (skip delta comparison)}';

    protected $description = 'Pull the database and assets from a remote Laravel environment';

    public function handle(): int
    {
        $remote = rtrim((string) config('laravel-sync.remote'), '/');
        $token = (string) config('laravel-sync.token');

        if (empty($remote)) {
            $this->error('No remote URL configured. Set LARAVEL_SYNC_REMOTE in your .env file.');
            return self::FAILURE;
        }

        if (empty($token)) {
            $this->error('No sync token configured. Set LARAVEL_SYNC_TOKEN in your .env file.');
            return self::FAILURE;
        }

        $configuredPaths = config('laravel-sync.paths', []);
        $available = array_merge(['database'], array_keys($configuredPaths));

        $targets = $this->option('only')
            ? array_map('trim', explode(',', $this->option('only')))
            : $available;

        // Database
        if (in_array('database', $targets, true)) {
            $result = $this->pullDatabase($remote, $token);

            if ($result !== self::SUCCESS) {
                return $result;
            }
        }

        // Assets
        $assetKeys = array_values(array_filter($targets, fn ($k) => isset($configuredPaths[$k])));

        if (! empty($assetKeys)) {
            $result = $this->pullAssets($remote, $token, $assetKeys);

            if ($result !== self::SUCCESS) {
                return $result;
            }
        }

        if (! $this->option('dry-run')) {
            $this->newLine();
            $this->info('✓ Sync complete.');
        }

        return self::SUCCESS;
    }

    /**
     * Download the remote database dump and import it into the local database.
     */
    private function pullDatabase(string $remote, string $token): int
    {
        $this->newLine();
        $this->line('  <info>database</info>:');

        if ($this->getLaravel()->environment('production')) {
            $this->error('    Refusing to import: local environment is "production".');
            return self::FAILURE;
        }

        $connection = config('laravel-sync.connection') ?: config('database.default');
        $config = config("database.connections.{$connection}");

        if (! $config) {
            $this->error("    Database connection [{$connection}] is not configured.");
            return self::FAILURE;
        }

        if (($config['driver'] ?? null) !== 'mysql') {
            $this->error('    Only MySQL / MariaDB connections are supported.');
            return self::FAILURE;
        }

        $dbName = $config['database'];

        if ($this->option('dry-run')) {
            $this->line("    Would download the remote dump and import it into <comment>{$dbName}</comment> (connection: {$connection}).");
            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            $this->newLine();
            $this->warn("    This will OVERWRITE all data in the local database '{$dbName}' (connection: {$connection}).");

            if (! $this->confirm('    Continue?')) {
                $this->info('    Skipped database.');
                return self::SUCCESS;
            }
        }

        // Download
        $this->output->write('    Downloading dump... ');

        $tempFile = tempnam(sys_get_temp_dir(), 'laravel-sync-db-') . '.sql.gz';
        $fp = fopen($tempFile, 'w');

        $ch = curl_init("{$remote}/_sync/database");
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}"],
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_CONNECTTIMEOUT => 30,
        ]);

        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $downloadSize = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        curl_close($ch);
        fclose($fp);

        if (! $success || $httpCode !== 200) {
            $this->error("Failed: HTTP {$httpCode}");
            @unlink($tempFile);
            return self::FAILURE;
        }

        $this->line('✓ (' . $this->formatBytes((int) $downloadSize) . ')');

        // Import
        $this->output->write('    Importing... ');

        $defaultsFile = $this->writeMysqlDefaults($config);

        $cmd = sprintf(
            'gunzip -c %s | mysql --defaults-extra-file=%s %s 2>&1',
            escapeshellarg($tempFile),
            escapeshellarg($defaultsFile),
            escapeshellarg($dbName)
        );

        exec($cmd, $output, $exitCode);

        @unlink($tempFile);
        @unlink($defaultsFile);

        if ($exitCode !== 0) {
            $this->error('Failed to import database.');
            $this->line('    ' . implode("\n    ", $output));
            return self::FAILURE;
        }

        $this->line('✓');

        return self::SUCCESS;
    }

    /**
     * Sync one or more asset directories using delta comparison.
     */
    private function pullAssets(string $remote, string $token, array $keys): int
    {
        $paths = implode(',', $keys);

        $this->newLine();
        $this->info("Fetching file list from {$remote}...");
        $remoteManifest = $this->fetchManifest($remote, $token, $paths);

        if ($remoteManifest === null) {
            return self::FAILURE;
        }

        $configuredPaths = config('laravel-sync.paths', []);
        $fullSync = $this->option('full');

        foreach ($keys as $key) {
            if (! isset($configuredPaths[$key]) || ! isset($remoteManifest[$key])) {
                continue;
            }

            $targetDir = base_path($configuredPaths[$key]);
            $remoteFiles = $remoteManifest[$key];

            // Build local manifest for comparison
            $localFiles = is_dir($targetDir) && ! $fullSync
                ? $this->buildLocalManifest($targetDir)
                : [];

            // Calculate diff
            $newFiles = [];
            $changedFiles = [];
            $deletedFiles = [];
            $unchangedCount = 0;

            foreach ($remoteFiles as $file => $meta) {
                if (! isset($localFiles[$file])) {
                    $newFiles[$file] = $meta;
                } elseif ($localFiles[$file]['hash'] !== $meta['hash']) {
                    $changedFiles[$file] = $meta;
                } else {
                    $unchangedCount++;
                }
            }

            foreach ($localFiles as $file => $meta) {
                if (! isset($remoteFiles[$file])) {
                    $deletedFiles[] = $file;
                }
            }

            $downloadFiles = array_merge($newFiles, $changedFiles);
            $downloadSize = array_sum(array_column($downloadFiles, 'size'));

            // Show summary
            $this->newLine();
            $this->line("  <info>{$key}</info>:");
            $this->line("    Unchanged: {$unchangedCount} files");

            if (count($newFiles) > 0) {
                $this->line("    New:       <comment>" . count($newFiles) . ' files</comment>');
            }

            if (count($changedFiles) > 0) {
                $this->line("    Changed:   <comment>" . count($changedFiles) . ' files</comment>');
            }

            if (count($deletedFiles) > 0) {
                $this->line("    Deleted:   <comment>" . count($deletedFiles) . ' files</comment>');
            }

            if (empty($downloadFiles) && empty($deletedFiles)) {
                $this->line('    <info>Already up to date.</info>');
                continue;
            }

            $this->line("    Download:  " . $this->formatBytes($downloadSize));

            if ($this->option('dry-run')) {
                continue;
            }

            // Confirmation
            if (! $this->option('force') && ! $this->confirm("    Apply changes to {$key}?")) {
                $this->info("    Skipped {$key}.");
                continue;
            }

            // Full sync if everything is new (no local files) or --full flag
            if ($fullSync || empty($localFiles)) {
                $result = $this->pullFullArchive($remote, $token, $key, $targetDir);

                if ($result !== self::SUCCESS) {
                    return $result;
                }

                continue;
            }

            // Delta sync: download only changed/new files
            if (! empty($downloadFiles)) {
                $result = $this->pullPartialArchive($remote, $token, $key, $targetDir, array_keys($downloadFiles));

                if ($result !== self::SUCCESS) {
                    return $result;
                }
            }

            // Delete removed files
            if (! empty($deletedFiles)) {
                $this->output->write("    Deleting " . count($deletedFiles) . ' files... ');

                foreach ($deletedFiles as $file) {
                    $filePath = $targetDir . '/' . $file;

                    if (is_file($filePath)) {
                        unlink($filePath);
                    }
                }

                // Clean up empty directories
                $this->cleanEmptyDirs($targetDir);
                $this->line('✓');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Write a temporary MySQL defaults file so credentials never appear in
     * the process list.
     */
    private function writeMysqlDefaults(array $config): string
    {
        $defaultsFile = tempnam(sys_get_temp_dir(), 'laravel-sync-my-');

        $lines = [
            '[client]',
            'host=' . ($config['host'] ?? '127.0.0.1'),
            'port=' . ($config['port'] ?? 3306),
            'user=' . ($config['username'] ?? ''),
            'password="' . ($config['password'] ?? '') . '"',
        ];

        if (! empty($config['unix_socket'])) {
            $lines[] = 'socket=' . $config['unix_socket'];
        }

        file_put_contents($defaultsFile, implode("\n", $lines) . "\n");
        chmod($defaultsFile, 0600);

        return $defaultsFile;
    }

    private function pullFullArchive(string $remote, string $token, string $key, string $targetDir): int
    {
        // Clean target directory
        if (is_dir($targetDir)) {
            $this->output->write("    Cleaning... ");
            $this->deleteDirectory($targetDir);
            $this->line('✓');
        }

        mkdir($targetDir, 0755, true);

        // Download full tar.gz
        $this->output->write("    Downloading... ");

        $tempFile = tempnam(sys_get_temp_dir(), "laravel-sync-{$key}-") . '.tar.gz';
        $fp = fopen($tempFile, 'w');

        $url = "{$remote}/_sync/archive?" . http_build_query(['path' => $key]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}"],
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_CONNECTTIMEOUT => 30,
        ]);

        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $downloadSize = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        curl_close($ch);
        fclose($fp);

        if (! $success || $httpCode !== 200) {
            $this->error("Failed: HTTP {$httpCode}");
            @unlink($tempFile);
            return self::FAILURE;
        }

        $this->line('✓ (' . $this->formatBytes((int) $downloadSize) . ')');

        // Extract
        $this->output->write("    Extracting... ");
        exec(sprintf('tar xzf %s -C %s', escapeshellarg($tempFile), escapeshellarg($targetDir)), $output, $exitCode);
        @unlink($tempFile);

        if ($exitCode !== 0) {
            $this->error('Failed to extract archive.');
            return self::FAILURE;
        }

        $this->line('✓');

        return self::SUCCESS;
    }

    private function pullPartialArchive(string $remote, string $token, string $key, string $targetDir, array $files): int
    {
        $this->output->write("    Downloading " . count($files) . ' files... ');

        $tempFile = tempnam(sys_get_temp_dir(), "laravel-sync-{$key}-partial-") . '.tar.gz';
        $fp = fopen($tempFile, 'w');

        $url = "{$remote}/_sync/archive-partial";
        $postData = json_encode(['path' => $key, 'files' => $files]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$token}",
                'Content-Type: application/json',
            ],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postData,
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_CONNECTTIMEOUT => 30,
        ]);

        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $downloadSize = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        curl_close($ch);
        fclose($fp);

        if (! $success || $httpCode !== 200) {
            $this->error("Failed: HTTP {$httpCode}");
            @unlink($tempFile);
            return self::FAILURE;
        }

        $this->line('✓ (' . $this->formatBytes((int) $downloadSize) . ')');

        // Extract (overwrites existing files)
        $this->output->write("    Extracting... ");
        exec(sprintf('tar xzf %s -C %s', escapeshellarg($tempFile), escapeshellarg($targetDir)), $output, $exitCode);
        @unlink($tempFile);

        if ($exitCode !== 0) {
            $this->error('Failed to extract archive.');
            return self::FAILURE;
        }

        $this->line('✓');

        return self::SUCCESS;
    }

    private function buildLocalManifest(string $directory): array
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

    private function fetchManifest(string $remote, string $token, string $paths): ?array
    {
        $ch = curl_init("{$remote}/_sync/manifest?" . http_build_query(['paths' => $paths]));
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 60,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            $this->error("Failed to fetch manifest: HTTP {$httpCode}");
            return null;
        }

        return json_decode($response, true);
    }

    private function deleteDirectory(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($dir);
    }

    private function cleanEmptyDirs(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                $path = $file->getPathname();

                if (count(scandir($path)) === 2) { // Only . and ..
                    rmdir($path);
                }
            }
        }
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }
}
