<?php

use App\Http\Controllers\Api\V1\Inbox\ChatWidgetController;
use App\Http\Controllers\Api\V1\Inbox\WidgetChatController;
use Illuminate\Support\Facades\Route;

/* Website chat widgets: set up by administrators. */
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:administrator'])->prefix('chat-widgets')->group(function () {
    Route::get('/', [ChatWidgetController::class, 'index']);
    Route::post('/', [ChatWidgetController::class, 'store']);
    Route::get('{id}', [ChatWidgetController::class, 'show'])->whereUuid('id');
    Route::patch('{id}', [ChatWidgetController::class, 'update'])->whereUuid('id');
    Route::delete('{id}', [ChatWidgetController::class, 'destroy'])->whereUuid('id');
});

/* Called by the widget on the customer's website: no sign-in, a visitor secret in X-Visitor-Token. */
Route::prefix('widget/{key}')->where(['key' => 'wgt_[A-Za-z0-9]+'])->group(function () {
    Route::get('config', [WidgetChatController::class, 'config'])->middleware('throttle:240,1,widget-config');
    Route::post('session', [WidgetChatController::class, 'session'])->middleware('throttle:20,1,widget-session');
    Route::post('profile', [WidgetChatController::class, 'profile'])->middleware('throttle:20,1,widget-profile');
    Route::get('messages', [WidgetChatController::class, 'messages'])->middleware('throttle:600,1,widget-read');
    Route::post('messages', [WidgetChatController::class, 'send'])->middleware('throttle:120,1,widget-send');
    Route::post('uploads', [WidgetChatController::class, 'upload'])->middleware('throttle:30,1,widget-upload');
});
