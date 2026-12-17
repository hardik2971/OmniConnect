<?php

use App\Http\Controllers\Api\V1\Inbox\EmailChannelController;
use App\Http\Controllers\Api\V1\Templates\EmailTemplateController;
use Illuminate\Support\Facades\Route;

/* The email channel (SMTP + IMAP mailboxes) and email templates made with the block builder. */
Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::middleware('role:administrator')->group(function () {
        Route::post('channels/email/test', [EmailChannelController::class, 'test'])->middleware('throttle:10,1');
        Route::post('channels/{id}/email/sync', [EmailChannelController::class, 'sync'])->whereUuid('id')->middleware('throttle:10,1');
    });

    Route::middleware('role:operator')->group(function () {
        Route::get('email/messages/{id}/html', [EmailChannelController::class, 'html'])->whereUuid('id');
        Route::post('email-templates/{id}/send', [EmailTemplateController::class, 'send'])->whereUuid('id')->middleware('throttle:30,1');
    });

    Route::prefix('email-templates')->group(function () {
        Route::get('merge-tags', [EmailTemplateController::class, 'tags']);
        Route::get('/', [EmailTemplateController::class, 'index']);
        Route::get('{id}', [EmailTemplateController::class, 'show'])->whereUuid('id');
        Route::middleware('role:template_manager')->group(function () {
            Route::post('preview', [EmailTemplateController::class, 'preview'])->middleware('throttle:60,1');
            Route::post('/', [EmailTemplateController::class, 'store']);
            Route::patch('{id}', [EmailTemplateController::class, 'update'])->whereUuid('id');
            Route::post('{id}/test-send', [EmailTemplateController::class, 'testSend'])->whereUuid('id')->middleware('throttle:10,1');
            Route::delete('{id}', [EmailTemplateController::class, 'destroy'])->whereUuid('id');
        });
    });
});
