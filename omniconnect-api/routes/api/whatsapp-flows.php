<?php

use App\Http\Controllers\Api\V1\WhatsAppFlowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('whatsapp-flows')->group(function () {
    // Literal paths before {id}.
    Route::get('published', [WhatsAppFlowController::class, 'published']);
    Route::get('{id}', [WhatsAppFlowController::class, 'show'])->whereUuid('id');
    Route::get('/', [WhatsAppFlowController::class, 'index']);
    Route::middleware('role:automation_manager,template_manager')->group(function () {
        Route::patch('{id}', [WhatsAppFlowController::class, 'update'])->whereUuid('id');
        Route::post('sync', [WhatsAppFlowController::class, 'sync'])->middleware('throttle:10,1');
        Route::post('/', [WhatsAppFlowController::class, 'store']);
        Route::delete('{id}', [WhatsAppFlowController::class, 'destroy'])->whereUuid('id');
    });
});
