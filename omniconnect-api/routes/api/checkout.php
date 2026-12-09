<?php

use App\Http\Controllers\Api\V1\Commerce\CheckoutController;
use Illuminate\Support\Facades\Route;

// Commerce → Catalog checkout (address capture + payment step for WhatsApp catalog orders).
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('checkout')->group(function () {
    Route::get('settings', [CheckoutController::class, 'show']);
    Route::put('settings', [CheckoutController::class, 'update']);
    Route::get('storefront', [CheckoutController::class, 'storefront']);
    Route::get('address-flow', [CheckoutController::class, 'addressFlow']);
    Route::post('address-flow/provision', [CheckoutController::class, 'provisionAddressFlow']);
});
