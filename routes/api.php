<?php

use Illuminate\Support\Facades\Route;

Route::post('/push/subscribe', [App\Http\Controllers\PushController::class, 'subscribe']);

Route::prefix('santunan-ramadhan')->middleware(\App\Http\Middleware\SantunanIntegrationAccess::class)
    ->name('api.santunan-ramadhan.')->group(function (): void {
        foreach (['periods', 'sources', 'snapshot'] as $action) {
            Route::get('/'.$action, [\App\Http\Controllers\Api\SantunanSnapshotController::class, $action])->name($action);
        }
    });
