<?php

use App\Http\Controllers\Api\V1\Settings\WhatsAppBusinessAccountController as Waba;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('settings/whatsapp-business-account')->group(function () {
    Route::get('/', [Waba::class, 'show']);
    Route::get('channel-status', [Waba::class, 'channelStatus']);
    Route::get('catalog', [Waba::class, 'catalog']);
    Route::get('catalog/products', [Waba::class, 'catalogProducts']);
    Route::get('catalog/sets', [Waba::class, 'catalogSets']);

    Route::middleware('role:administrator')->group(function () {
        Route::post('/', [Waba::class, 'connect']);
        Route::put('/', [Waba::class, 'update']);
        Route::delete('/', [Waba::class, 'disconnect']);
        Route::post('embedded-signup', [Waba::class, 'embeddedSignup'])->middleware('throttle:10,1');
        Route::post('sync-app-data', [Waba::class, 'syncAppData'])->middleware('throttle:10,1');
        Route::post('profile/sync', [Waba::class, 'syncProfile'])->middleware('throttle:10,1');
        Route::post('profile-picture', [Waba::class, 'uploadPicture']);
        Route::post('profile-picture/sync', [Waba::class, 'syncPicture']);
        Route::delete('profile-picture', [Waba::class, 'removePicture']);
        Route::post('catalog/connect', [Waba::class, 'connectCatalog']);
        Route::delete('catalog', [Waba::class, 'disconnectCatalog']);
    });
});
