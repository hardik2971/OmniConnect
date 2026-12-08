<?php

use App\Http\Controllers\Api\V1\Commerce\CreemConnectorController;
use Illuminate\Support\Facades\Route;

// Both called by Creem, never by the app: the webhook is verified against the merchant's webhook
// secret (creem-signature), the return redirect against their API key.
Route::prefix('connectors/creem')->group(function () {
    Route::post('webhook', [CreemConnectorController::class, 'webhook']);
    Route::get('return', [CreemConnectorController::class, 'paymentReturn']);
});

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('connectors/creem')->group(function () {
    Route::get('status', [CreemConnectorController::class, 'status']);
    Route::get('setup', [CreemConnectorController::class, 'setup']);
    Route::post('connect', [CreemConnectorController::class, 'connect']);
    Route::post('recheck', [CreemConnectorController::class, 'recheck']);
    Route::post('disconnect', [CreemConnectorController::class, 'disconnect']);
});
