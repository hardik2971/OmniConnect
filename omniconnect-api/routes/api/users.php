<?php

use App\Http\Controllers\Api\V1\Users\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('users')->group(function () {
    Route::get('names', [UserController::class, 'names']);
    Route::get('/', [UserController::class, 'index']);
    Route::post('profile-picture', [UserController::class, 'uploadPicture']);
    Route::delete('profile-picture', [UserController::class, 'removePicture']);
    Route::post('transfer-ownership', [UserController::class, 'transferOwnership']);
    Route::get('{id}', [UserController::class, 'show'])->whereUuid('id');

    Route::middleware('role:administrator')->group(function () {
        Route::post('/', [UserController::class, 'store']);
        Route::patch('{id}', [UserController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [UserController::class, 'destroy'])->whereUuid('id');
        Route::post('{id}/reset-password', [UserController::class, 'resetPassword'])->whereUuid('id');
        Route::post('{id}/logout-sessions', [UserController::class, 'logoutSessions'])->whereUuid('id');
    });
});
