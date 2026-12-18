<?php

use App\Http\Controllers\Api\V1\Crm\AppointmentController;
use App\Http\Controllers\Api\V1\Crm\DealController;
use App\Http\Controllers\Api\V1\Crm\PipelineController;
use App\Http\Controllers\Api\V1\Crm\PublicBookingController;
use App\Http\Controllers\Api\V1\Crm\SchedulingLinkController;
use App\Http\Controllers\Api\V1\Crm\StaffController;
use Illuminate\Support\Facades\Route;

// The pipeline list (names and stages) also fills the chatbot's "create deal" step.
Route::get('pipelines', [PipelineController::class, 'index'])
    ->middleware(['auth:sanctum', 'business', 'business.required', 'role:contact_manager,operator,automation_manager']);

// Deals, staff and appointments are for the people who work with contacts; setup is for administrators.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:contact_manager,operator'])->group(function () {
    Route::prefix('pipelines')->group(function () {
        Route::get('{id}/board', [PipelineController::class, 'board'])->whereUuid('id');
        Route::get('{id}/stats', [PipelineController::class, 'stats'])->whereUuid('id');
        Route::middleware('role:contact_manager')->group(function () {
            Route::post('/', [PipelineController::class, 'store']);
            Route::patch('{id}', [PipelineController::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [PipelineController::class, 'destroy'])->whereUuid('id');
            Route::post('{id}/stages', [PipelineController::class, 'storeStage'])->whereUuid('id');
            Route::put('{id}/stages/order', [PipelineController::class, 'reorderStages'])->whereUuid('id');
        });
    });
    Route::prefix('pipeline-stages')->middleware('role:contact_manager')->group(function () {
        Route::patch('{id}', [PipelineController::class, 'updateStage'])->whereUuid('id');
        Route::delete('{id}', [PipelineController::class, 'destroyStage'])->whereUuid('id');
    });

    Route::prefix('deals')->group(function () {
        Route::get('/', [DealController::class, 'index']);
        Route::post('/', [DealController::class, 'store']);
        Route::get('{id}', [DealController::class, 'show'])->whereUuid('id');
        Route::patch('{id}', [DealController::class, 'update'])->whereUuid('id');
        Route::patch('{id}/move', [DealController::class, 'move'])->whereUuid('id');
        Route::patch('{id}/status', [DealController::class, 'status'])->whereUuid('id');
        Route::delete('{id}', [DealController::class, 'destroy'])->whereUuid('id');
    });

    foreach (['staff' => StaffController::class, 'scheduling-links' => SchedulingLinkController::class] as $prefix => $controller) {
        Route::prefix($prefix)->group(function () use ($controller) {
            Route::get('/', [$controller, 'index']);
            Route::get('{id}', [$controller, 'show'])->whereUuid('id');
            Route::middleware('role:administrator')->group(function () use ($controller) {
                Route::post('/', [$controller, 'store']);
                Route::patch('{id}', [$controller, 'update'])->whereUuid('id');
                Route::delete('{id}', [$controller, 'destroy'])->whereUuid('id');
            });
        });
    }

    Route::post('staff/{id}/google-calendar/verify', [StaffController::class, 'verifyCalendar'])->whereUuid('id')->middleware(['role:administrator', 'throttle:20,1']);

    Route::prefix('appointments')->group(function () {
        Route::get('/', [AppointmentController::class, 'index']);
        Route::post('/', [AppointmentController::class, 'store']);
        Route::patch('{id}', [AppointmentController::class, 'update'])->whereUuid('id');
    });
});

// Public booking page.
Route::prefix('booking/{slug}')->where(['slug' => '[a-z0-9\-]{1,80}'])->group(function () {
    Route::get('/', [PublicBookingController::class, 'show'])->middleware('throttle:60,1');
    Route::get('slots', [PublicBookingController::class, 'slots'])->middleware('throttle:60,1');
    Route::post('/', [PublicBookingController::class, 'store'])->middleware('throttle:10,1');
});
