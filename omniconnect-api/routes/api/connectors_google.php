<?php

use App\Http\Controllers\Api\V1\Connectors\GoogleSheetsController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

Route::prefix('connectors/google')->group(function () {
    // Google redirects the browser here (no app auth; the signed `state` carries the business).
    Route::get('callback', [GoogleSheetsController::class, 'callback']);

    Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
        Route::get('status', [GoogleSheetsController::class, 'status']);
        Route::middleware('role:administrator')->group(function () {
            Route::get('connect', [GoogleSheetsController::class, 'connect'])->middleware(EnsureEntitlement::class.':integration:google');
            Route::get('access-token', [GoogleSheetsController::class, 'accessToken']);
            Route::post('disconnect', [GoogleSheetsController::class, 'disconnect']);
            Route::post('sheets/metadata', [GoogleSheetsController::class, 'metadata']);
            Route::post('sheets/read', [GoogleSheetsController::class, 'read']);
            Route::post('sheets/append', [GoogleSheetsController::class, 'append']);
            Route::post('sheets/update', [GoogleSheetsController::class, 'update']);
        });
    });
});
