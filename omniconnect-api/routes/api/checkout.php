<?php

use App\Http\Controllers\Api\V1\Commerce\CheckoutController;
use Illuminate\Support\Facades\Route;

// Commerce → Catalog checkout (address capture + payment step for WhatsApp catalog orders).
// Reads stay open: the store currency in GET settings is shown in the inbox (operators) too.
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('checkout')->group(function () {
    Route::get('settings', [CheckoutController::class, 'show']);
    Route::get('storefront', [CheckoutController::class, 'storefront']);
    Route::get('address-flow', [CheckoutController::class, 'addressFlow']);
    Route::middleware('role:automation_manager')->group(function () {
        Route::put('settings', [CheckoutController::class, 'update']);
        Route::post('address-flow/provision', [CheckoutController::class, 'provisionAddressFlow']);
    });
});
