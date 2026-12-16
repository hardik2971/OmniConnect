<?php

use App\Http\Controllers\Api\V1\Support\SupportDeskController;
use App\Http\Controllers\Api\V1\Support\SupportTicketController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('support-tickets')->group(function () {
    Route::get('/', [SupportTicketController::class, 'index']);
    Route::post('/', [SupportTicketController::class, 'store'])->middleware('throttle:10,1');
    Route::get('{id}', [SupportTicketController::class, 'show'])->whereUuid('id');
    Route::post('{id}/messages', [SupportTicketController::class, 'reply'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('{id}/close', [SupportTicketController::class, 'close'])->whereUuid('id');
    Route::get('{id}/messages/{messageId}/attachment', [SupportTicketController::class, 'attachment'])->whereUuid(['id', 'messageId']);
});

// The support desk of the OmniConnect team: tickets of every workspace.
Route::middleware(['auth:sanctum', 'business', 'support.agent'])->prefix('support-desk/tickets')->group(function () {
    Route::get('/', [SupportDeskController::class, 'index']);
    Route::get('{id}', [SupportDeskController::class, 'show'])->whereUuid('id');
    Route::post('{id}/messages', [SupportDeskController::class, 'reply'])->whereUuid('id')->middleware('throttle:60,1');
    Route::get('{id}/messages/{messageId}/attachment', [SupportDeskController::class, 'attachment'])->whereUuid(['id', 'messageId']);
});

// Answers from another help desk: the shared secret is checked in the controller.
Route::post('support-desk/tickets/{id}/reply', [SupportTicketController::class, 'answer'])->whereUuid('id')->middleware('throttle:60,1');
