<?php

use App\Http\Controllers\Api\V1\AI\AiController;
use Illuminate\Support\Facades\Route;

// Reference: ai.routes (auth only, no role gate).
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('ai')->group(function () {
    Route::get('status', [AiController::class, 'status']);
    Route::post('generate-image', [AiController::class, 'generateImage']);
    Route::post('campaign-copy', [AiController::class, 'campaignCopy']);
    Route::post('compliance-check', [AiController::class, 'complianceCheck']);
    Route::post('generate-flow', [AiController::class, 'generateFlow']);
    Route::post('edit-flow', [AiController::class, 'editFlow'])->middleware('throttle:20,1');

    Route::get('agent/knowledge', [AiController::class, 'getKnowledge']);
    Route::put('agent/knowledge', [AiController::class, 'saveKnowledge']);
    Route::delete('agent/knowledge', [AiController::class, 'deleteKnowledge']);
    Route::post('agent/ask', [AiController::class, 'ask']);
    Route::post('agent/trigger-conversation', [AiController::class, 'triggerConversation']);
    Route::post('agent/suggest-reply', [AiController::class, 'suggestReply']);
    Route::post('agent/rewrite', [AiController::class, 'rewrite'])->middleware('throttle:30,1');
});
