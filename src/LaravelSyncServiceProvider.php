<?php

namespace MarceliTo\LaravelSync;

use Illuminate\Support\ServiceProvider;
use MarceliTo\LaravelSync\Console\PullCommand;

class LaravelSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/laravel-sync.php', 'laravel-sync');
    }

    public function boot(): void
    {
        // Publish config
        $this->publishes([
            __DIR__ . '/../config/laravel-sync.php' => config_path('laravel-sync.php'),
        ], 'laravel-sync-config');

        // Register routes (serving side)
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');

        // Register commands (pulling side)
        if ($this->app->runningInConsole()) {
            $this->commands([
                PullCommand::class,
            ]);
        }
    }
}
