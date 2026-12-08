<?php

use App\Http\Controllers\Api\V1\Billing\BillingController;
use Illuminate\Support\Facades\Route;

// Reference: any authenticated member (validateToken only); writes are gated to billing managers here.
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('billing')->group(function () {
    Route::get('details', [BillingController::class, 'details']);
    Route::get('charges', [BillingController::class, 'charges']);
    Route::put('details', [BillingController::class, 'save'])->middleware('role:billing_manager');
});
