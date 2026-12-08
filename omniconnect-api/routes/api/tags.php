<?php

use App\Http\Controllers\Api\V1\TagController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('tags')->group(function () {
    Route::get('names', [TagController::class, 'names']);
    Route::get('/', [TagController::class, 'index']);
    Route::get('{id}', [TagController::class, 'show'])->whereUuid('id');
    Route::middleware('role:contact_manager,operator')->group(function () {
        Route::post('/', [TagController::class, 'store']);
        Route::patch('{id}', [TagController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [TagController::class, 'destroy'])->whereUuid('id');
    });
});
