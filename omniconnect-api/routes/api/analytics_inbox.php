<?php

use App\Http\Controllers\Api\V1\Analytics\InboxAnalyticsController as C;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

// Analytics: administrators + dashboard viewers. Reads are open on every plan; export and
// schedule writes are plan features (reference requireFeature).
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:dashboard_viewer'])
    ->prefix('analytics/inbox')->group(function () {
        Route::get('filters', [C::class, 'filters']);
        Route::get('overview', [C::class, 'overview']);
        Route::get('charts', [C::class, 'charts']);
        Route::get('messages', [C::class, 'messages']);
        Route::get('operator-performance', [C::class, 'operatorPerformance']);
        Route::get('export', [C::class, 'export'])->middleware(EnsureEntitlement::class.':advanced_analytics');

        Route::get('report-schedules', [C::class, 'listSchedules']);
        Route::middleware(EnsureEntitlement::class.':scheduled_reports')->group(function () {
            Route::post('report-schedules', [C::class, 'createSchedule']);
            Route::put('report-schedules/{id}', [C::class, 'updateSchedule'])->whereUuid('id');
            Route::delete('report-schedules/{id}', [C::class, 'deleteSchedule'])->whereUuid('id');
        });
    });
