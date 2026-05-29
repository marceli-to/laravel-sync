<?php

use Illuminate\Support\Facades\Route;
use MarceliTo\LaravelSync\Http\Controllers\SyncController;
use MarceliTo\LaravelSync\Http\Middleware\VerifySyncToken;

Route::prefix(config('laravel-sync.route_prefix', '_sync'))
    ->middleware(VerifySyncToken::class)
    ->group(function () {
        Route::get('database', [SyncController::class, 'database']);
        Route::get('manifest', [SyncController::class, 'manifest']);
        Route::get('archive', [SyncController::class, 'archive']);
        Route::post('archive-partial', [SyncController::class, 'archivePartial']);
    });
