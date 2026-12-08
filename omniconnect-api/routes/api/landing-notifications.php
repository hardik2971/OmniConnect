<?php

use App\Http\Controllers\Api\V1\Landing\LandingNotificationController as C;
use App\Http\Middleware\LandingRateLimit;
use Illuminate\Support\Facades\Route;

// Public (anonymous website visitors) — rate-limited per client instead of authenticated.
Route::prefix('landing-notifications')->group(function () {
    Route::middleware(LandingRateLimit::class)->group(function () {
        Route::post('subscribe', [C::class, 'subscribe']);
        Route::post('unsubscribe', [C::class, 'unsubscribe']);
        Route::post('forget', [C::class, 'forget']);
    });
    // Team broadcast, behind the shared `x-landing-push-secret` header.
    Route::post('send', [C::class, 'send']);
});
