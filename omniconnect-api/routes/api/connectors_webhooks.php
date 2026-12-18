<?php

use App\Http\Controllers\Api\V1\Connectors\ConnectorWebhookController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

// Connectors → Webhooks: developers (owner/administrator always pass). The list carries each endpoint's
// signing secret and the log carries the delivered payloads, so reads are gated too.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:developer'])->prefix('connectors/webhooks')->group(function () {
    Route::get('events', [ConnectorWebhookController::class, 'events']);
    Route::get('numbers', [ConnectorWebhookController::class, 'numbers']);
    Route::get('logs', [ConnectorWebhookController::class, 'logs']);
    Route::get('/', [ConnectorWebhookController::class, 'index']);
    Route::post('/', [ConnectorWebhookController::class, 'store'])->middleware([EnsureEntitlement::class.':webhooks', EnsureEntitlement::class.':webhook_endpoints']);
    Route::patch('{id}', [ConnectorWebhookController::class, 'update'])->whereUuid('id');
    Route::delete('{id}', [ConnectorWebhookController::class, 'destroy'])->whereUuid('id');
    Route::post('logs/{id}/retry', [ConnectorWebhookController::class, 'retry'])->whereUuid('id')->middleware('throttle:30,1');
    Route::post('{id}/test', [ConnectorWebhookController::class, 'test'])->whereUuid('id');
});
