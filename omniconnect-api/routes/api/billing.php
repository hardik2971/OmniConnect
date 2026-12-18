<?php

use App\Http\Controllers\Api\V1\Billing\BillingController;
use Illuminate\Support\Facades\Route;

// Invoice address and Meta charges: only the Billing pages use them (billing managers; owner/administrator always pass).
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:billing_manager'])->prefix('billing')->group(function () {
    Route::get('details', [BillingController::class, 'details']);
    Route::get('charges', [BillingController::class, 'charges']);
    Route::put('details', [BillingController::class, 'save']);
});
