<?php

use App\Http\Controllers\Api\V1\Commerce\CreemConnectorController;
use Illuminate\Support\Facades\Route;

// Both called by Creem, never by the app: the webhook is verified against the merchant's webhook
// secret (creem-signature), the return redirect against their API key.
Route::prefix('connectors/creem')->group(function () {
    Route::post('webhook', [CreemConnectorController::class, 'webhook']);
    Route::get('return', [CreemConnectorController::class, 'paymentReturn']);
    // The buyer's /pay/complete page (no session).
    Route::get('requests/{id}/public-status', [CreemConnectorController::class, 'publicStatus'])->whereUuid('id')->middleware('throttle:30,1');
});

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('connectors/creem')->group(function () {
    Route::get('status', [CreemConnectorController::class, 'status']);
    // Status is also shown on Connectors → Integrations (developers). Signing in with the merchant's keys happens
    // on Commerce → Payments: automation managers (owner/administrator always pass).
    Route::middleware('role:automation_manager')->group(function () {
        Route::get('setup', [CreemConnectorController::class, 'setup']);
        Route::post('connect', [CreemConnectorController::class, 'connect']);
        Route::post('recheck', [CreemConnectorController::class, 'recheck']);
        Route::post('disconnect', [CreemConnectorController::class, 'disconnect']);
    });
});
