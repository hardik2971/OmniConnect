<?php

use App\Http\Controllers\Api\V1\Groups\GroupController as G;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:operator'])->prefix('groups')->group(function () {
    Route::get('/', [G::class, 'index']);
    Route::post('sync', [G::class, 'sync'])->middleware('throttle:10,1');
    Route::post('/', [G::class, 'store']);
    Route::prefix('{id}')->whereUuid('id')->group(function () {
        Route::get('/', [G::class, 'show']);
        Route::put('/', [G::class, 'update']);
        Route::delete('/', [G::class, 'destroy']);
        Route::get('messages', [G::class, 'messages']);
        Route::post('messages', [G::class, 'sendMessage']);
        Route::post('media', [G::class, 'sendMedia']);
        Route::post('template', [G::class, 'sendTemplate']);
        Route::get('pins', [G::class, 'pins']);
        Route::get('messages/{messageId}/media', [G::class, 'media'])->whereUuid('messageId');
        Route::post('messages/{messageId}/pin', [G::class, 'pin'])->whereUuid('messageId');
        Route::post('messages/{messageId}/unpin', [G::class, 'unpin'])->whereUuid('messageId');
        Route::post('messages/{messageId}/read', [G::class, 'read'])->whereUuid('messageId');
        Route::delete('participants', [G::class, 'removeParticipants']);
        Route::get('invite-link', [G::class, 'inviteLink']);
        Route::post('invite-link/reset', [G::class, 'resetInviteLink']);
        Route::get('join-requests', [G::class, 'joinRequests']);
        Route::post('join-requests/approve', [G::class, 'approveJoinRequests']);
        Route::post('join-requests/reject', [G::class, 'rejectJoinRequests']);
    });
});
