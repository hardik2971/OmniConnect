<?php

use App\Http\Controllers\Api\V1\Campaigns\AdBuilderController;
use App\Http\Controllers\Api\V1\Campaigns\AdDraftController;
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
        Route::get('ad-sets', [AdsController::class, 'adSets'])->middleware('throttle:60,1');
        Route::get('ads', [AdsController::class, 'adsList'])->middleware('throttle:60,1');
        Route::get('analytics', [AdsController::class, 'analytics'])->middleware('throttle:60,1');

        Route::middleware('role:administrator')->group(function () {
            Route::get('accounts/available', [AdsController::class, 'available'])->middleware('throttle:30,1');
            Route::post('accounts', [AdsController::class, 'link'])->middleware(EnsureEntitlement::class.':meta_ads');
            Route::post('accounts/{id}/default', [AdsController::class, 'makeDefault'])->whereUuid('id');
            Route::delete('accounts/{id}', [AdsController::class, 'unlink'])->whereUuid('id');
            Route::post('campaigns', [AdsController::class, 'store'])->middleware([EnsureEntitlement::class.':meta_ads', 'throttle:10,1']);
            Route::patch('objects/{id}', [AdsController::class, 'status'])->whereNumber('id')->middleware('throttle:30,1');
            Route::delete('campaigns/{id}', [AdsController::class, 'destroy'])->whereNumber('id');

            // Any goal: estimate, pixels, Instant Forms and the Facebook permissions each goal needs.
            Route::post('estimate', [AdBuilderController::class, 'estimate'])->middleware('throttle:60,1');
            Route::get('pixels', [AdBuilderController::class, 'pixels'])->middleware('throttle:30,1');
            // Who and where: interests, cities and regions, the account's audiences, and placements by goal.
            Route::get('targeting/search', [AdBuilderController::class, 'searchTargeting'])->middleware('throttle:120,1');
            Route::get('audiences', [AdBuilderController::class, 'audiences'])->middleware('throttle:30,1');
            Route::get('placements', [AdBuilderController::class, 'placements']);
            Route::get('permissions', [AdBuilderController::class, 'permissions']);
            Route::get('lead-forms', [AdBuilderController::class, 'leadForms'])->middleware('throttle:30,1');
            Route::post('lead-forms', [AdBuilderController::class, 'storeLeadForm'])->middleware([EnsureEntitlement::class.':access', 'throttle:10,1']);
            Route::post('lead-forms/{formId}/sync', [AdBuilderController::class, 'syncLeadForm'])->whereNumber('formId')->middleware('throttle:10,1');

            // Unfinished new ads, kept here only.
            Route::get('drafts', [AdDraftController::class, 'index']);
            Route::get('drafts/{id}', [AdDraftController::class, 'show'])->whereUuid('id');
            Route::post('drafts', [AdDraftController::class, 'store'])->middleware('throttle:30,1');
            Route::patch('drafts/{id}', [AdDraftController::class, 'update'])->whereUuid('id');
            Route::delete('drafts/{id}', [AdDraftController::class, 'destroy'])->whereUuid('id');
        });
    });

    Route::prefix('social-posts')->middleware('role:broadcast_manager')->group(function () {
        Route::get('/', [SocialPostController::class, 'index']);
        Route::get('counts', [SocialPostController::class, 'counts']);
        Route::get('places', [SocialPostController::class, 'places'])->middleware('throttle:30,1');
        Route::post('/', [SocialPostController::class, 'store'])->middleware([EnsureEntitlement::class.':access', 'throttle:30,1']);
        Route::patch('{id}', [SocialPostController::class, 'update'])->whereUuid('id')->middleware(EnsureEntitlement::class.':access');
        Route::delete('{id}', [SocialPostController::class, 'destroy'])->whereUuid('id');
    });
});
