<?php

use App\Http\Controllers\Api\V1\Users\TeamController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('teams')->group(function () {
    Route::get('names', [TeamController::class, 'names']);
    Route::get('/', [TeamController::class, 'index']);
    Route::get('{teamId}', [TeamController::class, 'show'])->whereUuid('teamId');
    Route::middleware('role:administrator')->group(function () {
        Route::post('/', [TeamController::class, 'store']);
        Route::patch('{teamId}', [TeamController::class, 'update'])->whereUuid('teamId');
        Route::delete('{teamId}', [TeamController::class, 'destroy'])->whereUuid('teamId');
        Route::post('{teamId}/members', [TeamController::class, 'addMembersAction'])->whereUuid('teamId');
        Route::delete('{teamId}/members/{userId}', [TeamController::class, 'removeMember'])->whereUuid(['teamId', 'userId']);
    });
});
