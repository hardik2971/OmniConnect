<?php

use App\Http\Controllers\Api\V1\Connectors\ConnectedAccountController;
use App\Http\Controllers\Api\V1\Connectors\CrmFieldMappingController;
use App\Http\Controllers\Api\V1\Inbox\ChannelController;
use App\Http\Middleware\EnsureEntitlement;
use App\Services\Connectors\OAuthAccountService;
use Illuminate\Support\Facades\Route;

/* Outside channels and the accounts a business signs in to. */
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:administrator'])->group(function () {
    Route::prefix('channels')->group(function () {
        Route::get('/', [ChannelController::class, 'index']);
        Route::post('/', [ChannelController::class, 'store'])->middleware([EnsureEntitlement::class.':access', 'throttle:20,1']);
        Route::patch('whatsapp', [ChannelController::class, 'whatsapp']); // the main number on/off
        Route::patch('{id}', [ChannelController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [ChannelController::class, 'destroy'])->whereUuid('id');
    });

    Route::prefix('connected-accounts')->group(function () {
        $providers = array_keys(OAuthAccountService::PROVIDERS);
        Route::get('/', [ConnectedAccountController::class, 'index']);
        Route::get('meta/pages', [ConnectedAccountController::class, 'metaPages'])->middleware('throttle:30,1');
        Route::post('{provider}/start', [ConnectedAccountController::class, 'start'])->whereIn('provider', $providers)->middleware(EnsureEntitlement::class.':access');
        Route::post('{provider}/finish', [ConnectedAccountController::class, 'finish'])->whereIn('provider', $providers)->middleware('throttle:20,1');
        Route::patch('{provider}', [ConnectedAccountController::class, 'settings'])->whereIn('provider', ['google_calendar', 'salesforce', 'zoho']);
        Route::get('{provider}/field-mapping', [CrmFieldMappingController::class, 'show'])->whereIn('provider', ['salesforce', 'zoho'])->middleware('throttle:30,1');
        Route::put('{provider}/field-mapping', [CrmFieldMappingController::class, 'update'])->whereIn('provider', ['salesforce', 'zoho'])->middleware(['throttle:30,1', EnsureEntitlement::class.':crm_integrations']);
        Route::post('{provider}/sync', [ConnectedAccountController::class, 'sync'])->whereIn('provider', ['salesforce', 'zoho'])->middleware('throttle:10,1');
        Route::delete('{provider}', [ConnectedAccountController::class, 'disconnect'])->whereIn('provider', $providers);
    });
});
