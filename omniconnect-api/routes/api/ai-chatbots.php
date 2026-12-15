<?php

use App\Http\Controllers\Api\V1\AI\AiChatbotController;
use App\Http\Controllers\Api\V1\AI\KnowledgeSourceController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::prefix('ai/chatbots')->group(function () {
        // Also the pickers in the inbox.
        Route::get('names', [AiChatbotController::class, 'names']);
        Route::middleware('role:automation_manager')->group(function () {
            Route::get('/', [AiChatbotController::class, 'index']);
            Route::get('{id}', [AiChatbotController::class, 'show'])->whereUuid('id');
            Route::get('{id}/usage', [AiChatbotController::class, 'usage'])->whereUuid('id');
            Route::get('{id}/logs', [AiChatbotController::class, 'logs'])->where('id', 'all|[0-9a-fA-F-]{36}');
            Route::post('/', [AiChatbotController::class, 'store']);
            Route::patch('{id}', [AiChatbotController::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [AiChatbotController::class, 'destroy'])->whereUuid('id');
        });
    });

    Route::prefix('knowledge-bases')->group(function () {
        Route::get('{id}/sources', [KnowledgeSourceController::class, 'index'])->whereUuid('id');
        Route::get('sources/{sourceId}/chunks', [KnowledgeSourceController::class, 'chunks'])->whereUuid('sourceId');
        Route::post('{id}/query', [KnowledgeSourceController::class, 'query'])->whereUuid('id')->middleware('throttle:60,1');
        Route::middleware(['role:operator,automation_manager', EnsureEntitlement::class.':knowledge_base'])->group(function () {
            Route::post('{id}/sources', [KnowledgeSourceController::class, 'store'])->whereUuid('id')->middleware('throttle:30,1');
            Route::patch('sources/{sourceId}', [KnowledgeSourceController::class, 'update'])->whereUuid('sourceId');
            Route::post('sources/{sourceId}/reindex', [KnowledgeSourceController::class, 'reindex'])->whereUuid('sourceId')->middleware('throttle:30,1');
            Route::delete('sources/{sourceId}', [KnowledgeSourceController::class, 'destroy'])->whereUuid('sourceId');
        });
    });
});
