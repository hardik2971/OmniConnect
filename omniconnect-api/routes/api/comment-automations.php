<?php

use App\Http\Controllers\Api\V1\Automation\CommentRuleController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

/* Comment to DM: answer comments on Facebook Pages and Instagram posts in public and by private message. */
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('comment-automations')->group(function () {
    Route::get('/', [CommentRuleController::class, 'index']);
    Route::get('overview', [CommentRuleController::class, 'overview']);
    Route::get('activity', [CommentRuleController::class, 'activity']);
    Route::get('posts', [CommentRuleController::class, 'posts'])->middleware('throttle:30,1');
    Route::get('posts/lookup', [CommentRuleController::class, 'lookupPost'])->middleware('throttle:30,1');
    Route::post('channels/{id}/link', [CommentRuleController::class, 'link'])->whereUuid('id')->middleware(['throttle:10,1', EnsureEntitlement::class.':comment_to_dm']);
    Route::post('/', [CommentRuleController::class, 'store'])->middleware(EnsureEntitlement::class.':comment_to_dm');
    Route::get('{id}', [CommentRuleController::class, 'show'])->whereUuid('id');
    Route::patch('{id}', [CommentRuleController::class, 'update'])->whereUuid('id')->middleware(EnsureEntitlement::class.':comment_to_dm');
    Route::delete('{id}', [CommentRuleController::class, 'destroy'])->whereUuid('id');
});
