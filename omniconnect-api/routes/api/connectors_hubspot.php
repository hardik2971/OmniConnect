<?php

use App\Http\Controllers\Api\V1\Connectors\CrmFieldMappingController;
use App\Http\Controllers\Api\V1\Connectors\HubspotController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

Route::prefix('connectors/hubspot')->group(function () {
    // External callbacks — no app auth (OAuth state / HubSpot signature verified in the controller).
    Route::get('callback', [HubspotController::class, 'callback']);
    Route::post('webhook', [HubspotController::class, 'webhook']);
    Route::post('workflow-action', [HubspotController::class, 'workflowAction']);

    Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
        Route::get('status', [HubspotController::class, 'status']);
        Route::middleware('role:administrator')->group(function () {
            Route::get('connect', [HubspotController::class, 'connect'])->middleware([EnsureEntitlement::class.':crm_integrations', EnsureEntitlement::class.':integration:hubspot']);
            Route::post('disconnect', [HubspotController::class, 'disconnect']);
            Route::post('sync', [HubspotController::class, 'sync']);
            Route::get('field-mapping', [CrmFieldMappingController::class, 'show'])->defaults('provider', 'hubspot')->middleware('throttle:30,1');
            Route::put('field-mapping', [CrmFieldMappingController::class, 'update'])->defaults('provider', 'hubspot')->middleware(['throttle:30,1', EnsureEntitlement::class.':crm_integrations']);
        });
    });
});
