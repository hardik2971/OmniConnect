<?php

use App\Http\Controllers\Api\V1\Commerce\WooCommerceController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

Route::prefix('connectors/woocommerce')->group(function () {
    // Called by the store; the signature is checked in the controller.
    Route::post('webhook/{id}', [WooCommerceController::class, 'webhook'])->whereUuid('id');

    Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
        Route::get('status', [WooCommerceController::class, 'status']);
        Route::get('orders', [WooCommerceController::class, 'orders'])->middleware('role:automation_manager'); // store orders: Commerce
        Route::middleware('role:administrator')->group(function () {
            Route::post('connect', [WooCommerceController::class, 'connect'])->middleware(['throttle:10,1', EnsureEntitlement::class.':integration:woocommerce']);
            Route::put('settings', [WooCommerceController::class, 'settings']);
            Route::post('sync', [WooCommerceController::class, 'sync'])->middleware('throttle:10,1');
            Route::post('disconnect', [WooCommerceController::class, 'disconnect']);
        });
    });
});
