<?php

use App\Http\Controllers\Api\V1\Campaigns\AdsController;
use App\Http\Controllers\Api\V1\Campaigns\SocialPostController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

/* Meta ads and social posts. Spending money (ads) is for administrators; looking and posting also for broadcast managers. */
Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::prefix('ads')->middleware('role:administrator,broadcast_manager')->group(function () {
        Route::get('accounts', [AdsController::class, 'accounts']);
        Route::get('campaigns', [AdsController::class, 'campaigns'])->middleware('throttle:60,1');
        Route::get('campaigns/{id}', [AdsController::class, 'campaign'])->whereNumber('id')->middleware('throttle:60,1');
        Route::get('analytics', [AdsController::class, 'analytics'])->middleware('throttle:60,1');

        Route::middleware('role:administrator')->group(function () {
            Route::get('accounts/available', [AdsController::class, 'available'])->middleware('throttle:30,1');
            Route::post('accounts', [AdsController::class, 'link'])->middleware(EnsureEntitlement::class.':access');
            Route::post('accounts/{id}/default', [AdsController::class, 'makeDefault'])->whereUuid('id');
            Route::delete('accounts/{id}', [AdsController::class, 'unlink'])->whereUuid('id');
            Route::post('campaigns', [AdsController::class, 'store'])->middleware([EnsureEntitlement::class.':access', 'throttle:10,1']);
            Route::patch('objects/{id}', [AdsController::class, 'status'])->whereNumber('id')->middleware('throttle:30,1');
            Route::delete('campaigns/{id}', [AdsController::class, 'destroy'])->whereNumber('id');
        });
    });

    Route::prefix('social-posts')->middleware('role:broadcast_manager')->group(function () {
        Route::get('/', [SocialPostController::class, 'index']);
        Route::get('places', [SocialPostController::class, 'places'])->middleware('throttle:30,1');
        Route::post('/', [SocialPostController::class, 'store'])->middleware([EnsureEntitlement::class.':access', 'throttle:30,1']);
        Route::patch('{id}', [SocialPostController::class, 'update'])->whereUuid('id')->middleware(EnsureEntitlement::class.':access');
        Route::delete('{id}', [SocialPostController::class, 'destroy'])->whereUuid('id');
    });
});
