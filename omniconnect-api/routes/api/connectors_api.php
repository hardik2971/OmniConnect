<?php

use App\Http\Controllers\Api\V1\Connectors\ConnectorApiController;
use Illuminate\Support\Facades\Route;

// Connectors → API management is restricted to administrators (owner passes) and developers.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:developer'])
    ->prefix('connectors/api')->group(function () {
        Route::get('scopes', [ConnectorApiController::class, 'scopes']);
        Route::get('tokens', [ConnectorApiController::class, 'tokens']);
        Route::get('logs/stats', [ConnectorApiController::class, 'logStats']);
        Route::get('logs', [ConnectorApiController::class, 'logs']);
        Route::get('usage', [ConnectorApiController::class, 'usage']);
        Route::get('limits', [ConnectorApiController::class, 'limits']);
        Route::post('tokens', [ConnectorApiController::class, 'store']);
        Route::patch('tokens/{id}', [ConnectorApiController::class, 'update'])->whereUuid('id');
        Route::delete('tokens/{id}', [ConnectorApiController::class, 'revoke'])->whereUuid('id');
    });
