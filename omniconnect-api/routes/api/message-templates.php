<?php

use App\Http\Controllers\Api\V1\Templates\MessageTemplateController;
use App\Http\Controllers\Api\V1\Templates\TemplateCatalogController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::prefix('message-templates')->group(function () {
        Route::get('names', [MessageTemplateController::class, 'names']);
        Route::get('/', [MessageTemplateController::class, 'index']);
        Route::get('{id}', [MessageTemplateController::class, 'show'])->whereUuid('id');
        Route::middleware('role:template_manager')->group(function () {
            Route::post('/', [MessageTemplateController::class, 'store']);
            Route::post('import', [MessageTemplateController::class, 'import']);
            Route::post('sync', [MessageTemplateController::class, 'sync'])->middleware('throttle:10,1');
            Route::patch('{id}', [MessageTemplateController::class, 'update'])->whereUuid('id');
            Route::post('{id}/test-send', [MessageTemplateController::class, 'testSend'])->whereUuid('id')->middleware('throttle:10,1');
            Route::delete('{id}', [MessageTemplateController::class, 'destroy'])->whereUuid('id');
        });
    });

    Route::prefix('template-catalog')->group(function () {
        Route::get('industries', [TemplateCatalogController::class, 'industries']);
        Route::get('/', [TemplateCatalogController::class, 'index']);
        Route::get('{id}', [TemplateCatalogController::class, 'show']);
    });
});
