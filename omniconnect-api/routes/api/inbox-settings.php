<?php

use App\Http\Controllers\Api\V1\Inbox\KnowledgeBaseController as Kb;
use App\Http\Controllers\Api\V1\Settings\BusinessHoursController;
use App\Http\Controllers\Api\V1\Settings\InboxSettingController;
use App\Http\Controllers\Api\V1\Settings\TeamInboxSettingController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::get('business-hours', [BusinessHoursController::class, 'show']);
    Route::put('business-hours', [BusinessHoursController::class, 'update'])->middleware('role:administrator');

    Route::get('team-inbox-settings', [TeamInboxSettingController::class, 'show']);
    Route::patch('team-inbox-settings', [TeamInboxSettingController::class, 'update']);

    // Workspace-wide inbox rules (auto-assign, open-chat cap, auto-solve, welcome message).
    Route::get('inbox-settings', [InboxSettingController::class, 'show']);
    Route::put('inbox-settings', [InboxSettingController::class, 'update'])->middleware('role:administrator');

    Route::prefix('knowledge-bases')->group(function () {
        Route::get('/', [Kb::class, 'index']);
        Route::get('{id}', [Kb::class, 'show'])->whereUuid('id');
        Route::get('{id}/entries', [Kb::class, 'entries'])->whereUuid('id');
        // Writes need the plan's knowledge_base feature (reference kbWrite); reads stay open.
        Route::middleware(['role:operator,automation_manager', EnsureEntitlement::class.':knowledge_base'])->group(function () {
            Route::post('/', [Kb::class, 'store'])->middleware(EnsureEntitlement::class.':knowledge_bases_max');
            Route::delete('categories/{categoryId}', [Kb::class, 'removeCategory'])->whereUuid('categoryId');
            Route::patch('entries/{entryId}', [Kb::class, 'updateEntry'])->whereUuid('entryId');
            Route::delete('entries/{entryId}', [Kb::class, 'removeEntry'])->whereUuid('entryId');
            Route::patch('{id}', [Kb::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [Kb::class, 'destroy'])->whereUuid('id');
            Route::post('{id}/categories', [Kb::class, 'addCategory'])->whereUuid('id');
            Route::post('{id}/entries', [Kb::class, 'addEntry'])->whereUuid('id');
            Route::post('{id}/entries/from-messages', [Kb::class, 'entriesFromMessages'])->whereUuid('id');
        });
    });
});
