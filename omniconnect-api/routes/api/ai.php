<?php

use App\Http\Controllers\Api\V1\AI\AiController;
use Illuminate\Support\Facades\Route;

// Each AI helper is gated like the page that uses it (rbac.ts); owner/administrator always pass.
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('ai')->group(function () {
    Route::get('status', [AiController::class, 'status']);

    // Templates and campaigns.
    Route::middleware('role:template_manager,broadcast_manager')->group(function () {
        Route::post('campaign-copy', [AiController::class, 'campaignCopy']);
        Route::post('compliance-check', [AiController::class, 'complianceCheck']);
    });
    Route::post('generate-image', [AiController::class, 'generateImage'])->middleware('role:template_manager,broadcast_manager,automation_manager');

    // Chatbots and the AI agent's knowledge (Automation).
    Route::middleware('role:automation_manager')->group(function () {
        Route::post('generate-flow', [AiController::class, 'generateFlow']);
        Route::post('edit-flow', [AiController::class, 'editFlow'])->middleware('throttle:20,1');
        Route::get('agent/knowledge', [AiController::class, 'getKnowledge']);
        Route::put('agent/knowledge', [AiController::class, 'saveKnowledge']);
        Route::delete('agent/knowledge', [AiController::class, 'deleteKnowledge']);
        Route::post('agent/ask', [AiController::class, 'ask']);
    });

    // Inbox helpers.
    Route::post('agent/trigger-conversation', [AiController::class, 'triggerConversation'])->middleware('role:operator,automation_manager');
    Route::middleware('role:operator')->group(function () {
        Route::post('agent/suggest-reply', [AiController::class, 'suggestReply']);
        Route::post('agent/rewrite', [AiController::class, 'rewrite'])->middleware('throttle:30,1');
    });
});
