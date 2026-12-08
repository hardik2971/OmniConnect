<?php

use App\Http\Controllers\Api\V1\FeatureFlags\FeatureFlagController as C;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('feature-flags')->group(function () {
    Route::get('/', [C::class, 'index']);
    Route::post('evaluate', [C::class, 'evaluate']);
    Route::get('{id}', [C::class, 'show'])->whereUuid('id');
    Route::middleware('role:administrator')->group(function () {
        Route::post('/', [C::class, 'store']);
        Route::patch('{id}/toggle', [C::class, 'toggle'])->whereUuid('id');
        Route::patch('{id}', [C::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [C::class, 'destroy'])->whereUuid('id');
    });
});
