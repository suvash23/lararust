<?php

use App\Http\Controllers\Api\RustBridgeController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [RustBridgeController::class, 'health']);

Route::prefix('compute')->group(function (): void {
    Route::post('/hash', [RustBridgeController::class, 'hash']);
    Route::post('/stats', [RustBridgeController::class, 'stats']);
    Route::get('/logs', [RustBridgeController::class, 'logs']);
});
