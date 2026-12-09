<?php

use App\Http\Controllers\Api\V1\Sequences\SequenceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('sequences')->group(function () {
    Route::get('names', [SequenceController::class, 'names']);
    Route::get('/', [SequenceController::class, 'index']);
    Route::get('{id}', [SequenceController::class, 'show'])->whereUuid('id');
    Route::middleware('role:automation_manager,broadcast_manager')->group(function () {
        Route::post('/', [SequenceController::class, 'store']);
        Route::patch('{id}', [SequenceController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [SequenceController::class, 'destroy'])->whereUuid('id');
        Route::post('{id}/enroll', [SequenceController::class, 'enroll'])->whereUuid('id');
    });
});
