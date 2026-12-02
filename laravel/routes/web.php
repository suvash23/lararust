<?php

use App\Http\Controllers\LogDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', [LogDashboardController::class, 'index'])->name('dashboard');
Route::post('/logs/analyze', [LogDashboardController::class, 'analyze'])->name('logs.analyze');
Route::post('/logs/sample', [LogDashboardController::class, 'sample'])->name('logs.sample');

Route::get('/batches/{batch}', [LogDashboardController::class, 'show'])->name('batches.show');
Route::get('/batches/{batch}/export', [LogDashboardController::class, 'export'])->name('batches.export');
Route::delete('/batches/{batch}', [LogDashboardController::class, 'destroy'])->name('batches.destroy');
