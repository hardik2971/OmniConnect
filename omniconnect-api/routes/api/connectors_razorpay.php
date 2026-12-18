<?php

use App\Http\Controllers\Api\V1\Commerce\RazorpayConnectorController;
use Illuminate\Support\Facades\Route;

// Called by the merchant's own Razorpay account (no app auth; X-Razorpay-Signature verified against
// the webhook secret they saved when connecting).
Route::post('connectors/razorpay/webhook', [RazorpayConnectorController::class, 'webhook']);
// The buyer's /pay/complete page after a payment link (no session).
Route::get('connectors/razorpay/requests/{id}/public-status', [RazorpayConnectorController::class, 'publicStatus'])
    ->whereUuid('id')->middleware('throttle:30,1');

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('connectors/razorpay')->group(function () {
    Route::get('status', [RazorpayConnectorController::class, 'status']);
    // Status is also shown on Connectors → Integrations (developers). Signing in with the merchant's keys happens
    // on Commerce → Payments: automation managers (owner/administrator always pass).
    Route::middleware('role:automation_manager')->group(function () {
        Route::get('setup', [RazorpayConnectorController::class, 'setup']);
        Route::post('connect', [RazorpayConnectorController::class, 'connect']);
        Route::post('recheck', [RazorpayConnectorController::class, 'recheck']);
        Route::post('disconnect', [RazorpayConnectorController::class, 'disconnect']);
    });
});
