<?php

use App\Http\Controllers\Api\V1\Analytics\WhatsAppCallsAnalyticsController as C;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:dashboard_viewer'])
    ->prefix('analytics/whatsapp-calls')->group(function () {
        Route::get('filters', [C::class, 'filters']);
        Route::get('overview', [C::class, 'overview']);
        Route::get('charts', [C::class, 'charts']);
        Route::get('agent-performance', [C::class, 'agentPerformance']);
        Route::get('export', [C::class, 'export'])->middleware(EnsureEntitlement::class.':advanced_analytics');

        Route::get('report-schedules', [C::class, 'listSchedules']);
        Route::middleware(EnsureEntitlement::class.':scheduled_reports')->group(function () {
            Route::post('report-schedules', [C::class, 'createSchedule']);
            Route::put('report-schedules/{id}', [C::class, 'updateSchedule'])->whereUuid('id');
            Route::delete('report-schedules/{id}', [C::class, 'deleteSchedule'])->whereUuid('id');
        });
    });
