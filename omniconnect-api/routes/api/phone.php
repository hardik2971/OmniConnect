<?php

use App\Http\Controllers\Api\V1\Phone\PhoneCallController;
use App\Http\Controllers\Api\V1\Phone\PhoneLineController;
use App\Http\Controllers\Api\V1\Phone\VoiceBotController;
use App\Http\Controllers\Api\V1\Phone\VoiceCampaignController;
use App\Http\Controllers\Api\V1\Webhooks\ExotelPhoneWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\PhoneWebhookController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

/* Ordinary phone calls with voice bots, through the workspace's own Twilio numbers. */
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('phone')->group(function () {
    $write = EnsureEntitlement::class.':voice'; // phone calls and voice bots are a plan feature
    $minutes = EnsureEntitlement::class.':voice_minutes_per_month';

    // Operators too: they pick the Exotel number to call from.
    Route::get('lines', [PhoneLineController::class, 'index'])->middleware('role:operator,automation_manager,broadcast_manager');
    Route::middleware('role:administrator')->group(function () use ($write) {
        Route::post('lines', [PhoneLineController::class, 'store'])->middleware([$write, EnsureEntitlement::class.':phone_lines_max', 'throttle:20,1']);
        Route::patch('lines/{id}', [PhoneLineController::class, 'update'])->whereUuid('id')->middleware($write);
        Route::delete('lines/{id}', [PhoneLineController::class, 'destroy'])->whereUuid('id');
    });

    Route::get('voices', [VoiceBotController::class, 'voices']);
    Route::get('voice-bots/names', [VoiceBotController::class, 'names']);
    Route::middleware('role:automation_manager')->group(function () use ($write, $minutes) {
        Route::get('voice-bots', [VoiceBotController::class, 'index']);
        Route::get('voice-bots/{id}', [VoiceBotController::class, 'show'])->whereUuid('id');
        Route::post('voice-bots', [VoiceBotController::class, 'store'])->middleware($write);
        Route::patch('voice-bots/{id}', [VoiceBotController::class, 'update'])->whereUuid('id')->middleware($write);
        Route::delete('voice-bots/{id}', [VoiceBotController::class, 'destroy'])->whereUuid('id');
        Route::post('calls', [PhoneCallController::class, 'store'])->middleware([$write, $minutes, 'throttle:5,1']);
    });
    // Click-to-call through an Exotel number: Exotel rings the teammate's own phone, then the customer.
    Route::post('calls/connect', [PhoneCallController::class, 'connect'])->middleware(['role:operator,automation_manager,broadcast_manager', $write, $minutes, 'throttle:10,1']);
    Route::post('calls/{id}/end', [PhoneCallController::class, 'end'])->whereUuid('id')->middleware(['role:automation_manager,broadcast_manager', 'throttle:30,1']);
    Route::delete('calls/{id}/recording', [PhoneCallController::class, 'deleteRecording'])->whereUuid('id')->middleware('role:administrator');
    Route::delete('calls/{id}/voicemail', [PhoneCallController::class, 'deleteVoicemail'])->whereUuid('id')->middleware('role:administrator');

    Route::middleware('role:operator,dashboard_viewer,automation_manager,broadcast_manager')->group(function () {
        Route::get('calls', [PhoneCallController::class, 'index']);
        Route::get('calls/export', [PhoneCallController::class, 'export'])->middleware('throttle:20,1');
        Route::get('calls/live', [PhoneCallController::class, 'live']);
        Route::get('usage', [PhoneCallController::class, 'usage']);
        Route::get('calls/{id}/recording', [PhoneCallController::class, 'recording'])->whereUuid('id')->middleware('throttle:60,1');
        Route::get('calls/{id}/voicemail', [PhoneCallController::class, 'voicemail'])->whereUuid('id')->middleware('throttle:60,1');
        Route::get('calls/{id}', [PhoneCallController::class, 'show'])->whereUuid('id');
    });

    Route::prefix('campaigns')->middleware('role:broadcast_manager')->group(function () use ($write, $minutes) {
        Route::get('/', [VoiceCampaignController::class, 'index']);
        Route::get('{id}', [VoiceCampaignController::class, 'show'])->whereUuid('id');
        Route::get('{id}/people', [VoiceCampaignController::class, 'people'])->whereUuid('id');
        Route::post('/', [VoiceCampaignController::class, 'store'])->middleware([$write, $minutes, 'throttle:20,1']);
        Route::post('{id}/pause', [VoiceCampaignController::class, 'pause'])->whereUuid('id');
        Route::post('{id}/resume', [VoiceCampaignController::class, 'resume'])->whereUuid('id')->middleware([$write, $minutes]);
        Route::post('{id}/cancel', [VoiceCampaignController::class, 'cancel'])->whereUuid('id');
        Route::delete('{id}', [VoiceCampaignController::class, 'destroy'])->whereUuid('id');
    });
});

/* Twilio (public; every request is checked with the number's own Twilio signature, audio files with our own signed address). */
Route::prefix('webhooks/phone/{line}')->whereUuid('line')->group(function () {
    Route::post('answer', [PhoneWebhookController::class, 'answer']);
    Route::post('status', [PhoneWebhookController::class, 'status']);
    Route::post('calls/{call}/{step}', [PhoneWebhookController::class, 'call'])->whereUuid('call')->whereIn('step', ['start', 'turn', 'transferred', 'status', 'recording', 'flow', 'voicemail']);
    Route::get('audio/{media}', [PhoneWebhookController::class, 'audio'])->whereUuid('media')->name('phone.audio');
});

/* Exotel (public; Exotel signs nothing, so every address holds the line's own secret token). */
Route::match(['get', 'post'], 'webhooks/exotel/{line}/{token}/{step}', [ExotelPhoneWebhookController::class, 'handle'])
    ->whereUuid('line')->where('token', '[A-Za-z0-9]{48}')->whereIn('step', ['passthru', 'connect', 'status'])->middleware('throttle:240,1');
