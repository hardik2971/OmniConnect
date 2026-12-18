<?php

use App\Http\Controllers\Api\V1\AI\AiProviderController;
use App\Http\Middleware\EnsureEntitlement;
use App\Services\AI\AiProviderCatalog;
use Illuminate\Support\Facades\Route;

// Settings → AI providers: the workspace's own AI keys, token usage and spending limits (owner/administrator).
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:administrator'])
    ->prefix('ai-providers')->group(function () {
        $providers = array_keys(AiProviderCatalog::PROVIDERS);

        Route::get('/', [AiProviderController::class, 'index']);
        Route::put('settings', [AiProviderController::class, 'updateSettings']);
        Route::get('usage', [AiProviderController::class, 'usage']);
        Route::get('limits', [AiProviderController::class, 'limits']);
        Route::put('limits', [AiProviderController::class, 'updateLimits']);
        Route::put('{provider}', [AiProviderController::class, 'save'])->whereIn('provider', $providers)->middleware(EnsureEntitlement::class.':own_ai_keys');
        Route::post('{provider}/test', [AiProviderController::class, 'test'])->whereIn('provider', $providers);
        Route::get('{provider}/models', [AiProviderController::class, 'models'])->whereIn('provider', $providers);
        Route::delete('{provider}', [AiProviderController::class, 'destroy'])->whereIn('provider', $providers);
    });
