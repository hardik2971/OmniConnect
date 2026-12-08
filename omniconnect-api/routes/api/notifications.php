<?php

use App\Http\Controllers\Api\V1\Notifications\NotificationController;
use App\Http\Controllers\Api\V1\Notifications\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\Notifications\PushController;
use Illuminate\Support\Facades\Route;

// Service-worker action, authenticated by the signed action token (no session).
Route::post('push/actions/mark-read', [PushController::class, 'markReadAction'])->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('_simulate', [NotificationController::class, 'simulate'])->middleware('throttle:20,1');
        Route::patch('read-all', [NotificationController::class, 'readAll']);
        Route::patch('read', [NotificationController::class, 'read']);
        Route::patch('{id}', [NotificationController::class, 'update'])->whereUuid('id');
        Route::delete('/', [NotificationController::class, 'destroyAll']);
        Route::delete('{id}', [NotificationController::class, 'destroy'])->whereUuid('id');
    });

    Route::get('notification-preferences', [NotificationPreferenceController::class, 'show']);
    Route::patch('notification-preferences', [NotificationPreferenceController::class, 'update']);

    Route::prefix('push')->group(function () {
        Route::post('subscribe', [PushController::class, 'subscribe']);
        Route::post('unsubscribe', [PushController::class, 'unsubscribe']);
        Route::post('test', [PushController::class, 'test'])->middleware('throttle:10,1');
    });
});
