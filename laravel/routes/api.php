<?php

use App\Http\Controllers\Api\LogAnalyzerApiController;
use App\Http\Controllers\Api\RustBridgeController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [RustBridgeController::class, 'health']);

Route::prefix('compute')->group(function (): void {
    Route::post('/hash', [RustBridgeController::class, 'hash']);
    Route::post('/stats', [RustBridgeController::class, 'stats']);
    Route::get('/logs', [RustBridgeController::class, 'logs']);
});

Route::prefix('logs')->group(function (): void {
    Route::get('/batches', [LogAnalyzerApiController::class, 'batches']);
    Route::post('/analyze', [LogAnalyzerApiController::class, 'analyze']);
    Route::post('/sample', [LogAnalyzerApiController::class, 'sample']);
    Route::get('/batches/{batch}', [LogAnalyzerApiController::class, 'show']);
    Route::delete('/batches/{batch}', [LogAnalyzerApiController::class, 'destroy']);
});
