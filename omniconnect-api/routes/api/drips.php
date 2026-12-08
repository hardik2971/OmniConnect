<?php

use App\Http\Controllers\Api\V1\Campaigns\DripController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('drips')->group(function () {
    Route::get('names', [DripController::class, 'names']);
    Route::get('/', [DripController::class, 'index']);
    Route::get('{id}', [DripController::class, 'show'])->whereUuid('id');
    Route::middleware('role:broadcast_manager,automation_manager')->group(function () {
        Route::post('/', [DripController::class, 'store']);
        Route::patch('{id}', [DripController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [DripController::class, 'destroy'])->whereUuid('id');
    });
});
