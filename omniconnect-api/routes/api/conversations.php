<?php

use App\Http\Controllers\Api\V1\Inbox\CannedResponseController;
use App\Http\Controllers\Api\V1\Inbox\ConversationController;
use App\Http\Controllers\Api\V1\Inbox\ConversationNoteController;
use App\Http\Controllers\Api\V1\Inbox\ConversationShareController;
use App\Http\Controllers\Api\V1\Inbox\ConversationTagController;
use App\Http\Controllers\Api\V1\Inbox\MessageController;
use Illuminate\Support\Facades\Route;

/* Team inbox. Inbox access = operator (owner/administrator always pass). */
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:operator'])->group(function () {
    Route::prefix('conversations')->group(function () {
        Route::get('summary', [ConversationController::class, 'summary']);
        Route::get('channels', [ConversationController::class, 'channels']);
        Route::get('channel-contacts', [ConversationController::class, 'channelContacts']);
        Route::get('/', [ConversationController::class, 'index']);
        Route::post('/', [ConversationController::class, 'store']);

        Route::prefix('{id}')->whereUuid('id')->group(function () {
            Route::get('/', [ConversationController::class, 'show']);
            Route::patch('/', [ConversationController::class, 'update']);
            Route::delete('/', [ConversationController::class, 'destroy'])->middleware('role:administrator');
            Route::get('transcript', [ConversationController::class, 'transcript']);
            Route::get('ai-summary', [ConversationController::class, 'aiSummary'])->middleware('throttle:20,1');
            Route::post('ai-summary/regenerate', [ConversationController::class, 'regenerateAiSummary'])->middleware('throttle:10,1');
            Route::post('read', [ConversationController::class, 'read']);
            Route::post('unread', [ConversationController::class, 'unread']);
            Route::post('tags', [ConversationController::class, 'setTags']);
            Route::delete('tags/{tag}', [ConversationController::class, 'removeTag'])->where('tag', '.+');
            Route::post('assign', [ConversationController::class, 'assign']);
            Route::post('pin', [ConversationController::class, 'pin']);
            Route::post('unpin', [ConversationController::class, 'unpin']);
            Route::post('block', [ConversationController::class, 'block']);
            Route::post('unblock', [ConversationController::class, 'unblock']);
            Route::post('call', [ConversationController::class, 'call']);
            Route::post('send-product', [ConversationShareController::class, 'product'])->middleware('throttle:60,1');
            Route::post('send-form', [ConversationShareController::class, 'form'])->middleware('throttle:60,1');
            Route::post('send-discount', [ConversationShareController::class, 'discount'])->middleware('throttle:60,1');
            Route::post('send-catalog', [ConversationShareController::class, 'catalog'])->middleware('throttle:60,1');
            Route::post('typing', [ConversationController::class, 'typing'])->middleware('throttle:120,1');
        });

        // Messages nested under their conversation (front end).
        Route::prefix('{conversationId}/messages')->whereUuid('conversationId')->group(function () {
            Route::get('/', [MessageController::class, 'index']);
            Route::get('pins', [MessageController::class, 'pins']);
            Route::post('/', [MessageController::class, 'store'])->middleware('throttle:120,1');
            Route::post('batch', [MessageController::class, 'batch'])->middleware('throttle:30,1');
            Route::get('{messageId}/media', [MessageController::class, 'media'])->whereUuid('messageId');
            Route::post('{messageId}/retry', [MessageController::class, 'retry'])->whereUuid('messageId');
            Route::post('{messageId}/react', [MessageController::class, 'react'])->whereUuid('messageId');
            Route::post('{messageId}/pin', [MessageController::class, 'pin'])->whereUuid('messageId');
            Route::post('{messageId}/unpin', [MessageController::class, 'unpin'])->whereUuid('messageId');
        });
    });

    // Contract shape: /messages?conversation_id=… (body conversation_id for sends).
    Route::prefix('messages')->group(function () {
        Route::get('/', [MessageController::class, 'index']);
        Route::get('pins', [MessageController::class, 'pins']);
        Route::post('/', [MessageController::class, 'store'])->middleware('throttle:120,1');
        Route::post('batch', [MessageController::class, 'batch'])->middleware('throttle:30,1');
        Route::get('{messageId}/media', [MessageController::class, 'media'])->whereUuid('messageId');
        Route::post('{messageId}/retry', [MessageController::class, 'retry'])->whereUuid('messageId');
        Route::post('{messageId}/react', [MessageController::class, 'react'])->whereUuid('messageId');
        Route::post('{messageId}/pin', [MessageController::class, 'pin'])->whereUuid('messageId');
        Route::post('{messageId}/unpin', [MessageController::class, 'unpin'])->whereUuid('messageId');
    });

    Route::prefix('conversation-notes')->group(function () {
        Route::get('/', [ConversationNoteController::class, 'index']);
        Route::get('{id}', [ConversationNoteController::class, 'show'])->whereUuid('id');
        Route::post('/', [ConversationNoteController::class, 'store']);
        Route::patch('{id}', [ConversationNoteController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [ConversationNoteController::class, 'destroy'])->whereUuid('id');
    });

    Route::prefix('conversation-tags')->group(function () {
        Route::get('/', [ConversationTagController::class, 'index']);
        Route::get('{id}', [ConversationTagController::class, 'show'])->whereUuid('id');
        Route::post('/', [ConversationTagController::class, 'store']);
        Route::patch('{id}', [ConversationTagController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [ConversationTagController::class, 'destroy'])->whereUuid('id');
    });

    Route::prefix('canned-responses')->group(function () {
        Route::get('/', [CannedResponseController::class, 'index']);
        Route::get('{id}', [CannedResponseController::class, 'show'])->whereUuid('id');
        Route::post('/', [CannedResponseController::class, 'store']);
        Route::post('{id}/used', [CannedResponseController::class, 'used'])->whereUuid('id');
        Route::patch('{id}', [CannedResponseController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [CannedResponseController::class, 'destroy'])->whereUuid('id');
    });
});
