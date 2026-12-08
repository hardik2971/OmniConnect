<?php

use App\Http\Controllers\Api\V1\Materials\ContactAttributeMaterialController;
use App\Http\Controllers\Api\V1\Materials\MediaMaterialController;
use App\Http\Controllers\Api\V1\Materials\NotificationMaterialController;
use App\Http\Controllers\Api\V1\Materials\TeamAssignmentMaterialController;
use App\Http\Controllers\Api\V1\Materials\TextMaterialController;
use App\Http\Controllers\Api\V1\Materials\UserAssignmentMaterialController;
use Illuminate\Support\Facades\Route;

/* Reusable materials for automations, sequences and replies. Writes: operator / automation_manager. */
Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    $resource = function (string $prefix, string $controller, string $labelsPath) {
        Route::prefix($prefix)->group(function () use ($controller, $labelsPath) {
            Route::get($labelsPath, [$controller, 'labels']);
            Route::get('/', [$controller, 'index']);
            Route::get('{id}', [$controller, 'show'])->whereUuid('id');
            Route::middleware('role:operator,automation_manager')->group(function () use ($controller) {
                Route::post('/', [$controller, 'store']);
                Route::patch('{id}', [$controller, 'update'])->whereUuid('id');
                Route::delete('{id}', [$controller, 'destroy'])->whereUuid('id');
            });
        });
    };
    $resource('text-materials', TextMaterialController::class, 'titles');
    $resource('contact-attribute-materials', ContactAttributeMaterialController::class, 'names');
    $resource('user-assignment-materials', UserAssignmentMaterialController::class, 'names');
    $resource('team-assignment-materials', TeamAssignmentMaterialController::class, 'names');
    $resource('notification-materials', NotificationMaterialController::class, 'names');

    Route::prefix('media-materials')->group(function () {
        $types = 'image|video|audio|document|sticker';
        Route::get('{type}/titles', [MediaMaterialController::class, 'titles'])->where('type', $types);
        Route::get('{id}', [MediaMaterialController::class, 'show'])->whereUuid('id');
        Route::get('{type}', [MediaMaterialController::class, 'index'])->where('type', $types);
        Route::middleware('role:operator,automation_manager')->group(function () use ($types) {
            Route::post('upload/{type}', [MediaMaterialController::class, 'upload'])->where('type', $types);
            Route::patch('{id}', [MediaMaterialController::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [MediaMaterialController::class, 'destroy'])->whereUuid('id');
        });
    });
});
