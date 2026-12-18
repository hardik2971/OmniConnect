<?php

use App\Http\Controllers\Api\V1\Bot\BotController;
use Illuminate\Support\Facades\Route;

// Chatbots are the Automation module (rbac.ts): automation managers; owner/administrator always pass.
// The flow list is also a picker, but only on pages the same roles open (settings, commerce, automations).
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('bot')->group(function () {
    Route::post('flows/import', [BotController::class, 'import']);
    Route::post('webhook/test', [BotController::class, 'testWebhook']);
    Route::get('chatbot-settings', [BotController::class, 'settings']);
    Route::put('chatbot-settings', [BotController::class, 'updateSettings']);

    Route::post('flows', [BotController::class, 'store']);
    Route::get('flows', [BotController::class, 'index']);
    Route::get('flows/{flowId}', [BotController::class, 'show'])->whereUuid('flowId');
    Route::get('flows/{flowId}/runs', [BotController::class, 'runs'])->whereUuid('flowId');
    Route::post('flows/{flowId}/duplicate', [BotController::class, 'duplicate'])->whereUuid('flowId');
    Route::post('flows/{flowId}/upload-media', [BotController::class, 'uploadMedia'])->whereUuid('flowId');
    Route::post('flows/{flowId}/trigger-conversation', [BotController::class, 'triggerConversation'])->whereUuid('flowId');
    Route::put('flows/{flowId}/save', [BotController::class, 'save'])->whereUuid('flowId');
    Route::put('flows/{flowId}/phone-lines', [BotController::class, 'phoneLines'])->whereUuid('flowId')->middleware('role:administrator');
    Route::put('flows/{flowId}/draft', [BotController::class, 'saveDraft'])->whereUuid('flowId');
    Route::delete('flows/{flowId}/draft', [BotController::class, 'discardDraft'])->whereUuid('flowId');
    Route::post('flows/{flowId}/publish', [BotController::class, 'publish'])->whereUuid('flowId');
    Route::post('flows/{flowId}/simulate', [BotController::class, 'simulate'])->whereUuid('flowId')->middleware('throttle:60,1');
    Route::patch('flows/{flowId}', [BotController::class, 'update'])->whereUuid('flowId');
    Route::delete('flows/{flowId}', [BotController::class, 'destroy'])->whereUuid('flowId');
});
