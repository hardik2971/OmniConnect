<?php

use App\Http\Controllers\Api\V1\Inbox\UploadController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required', 'throttle:60,1'])->prefix('uploads')->group(function () {
    Route::post('/', [UploadController::class, 'store']);
    Route::post('batch', [UploadController::class, 'batch']);
});
