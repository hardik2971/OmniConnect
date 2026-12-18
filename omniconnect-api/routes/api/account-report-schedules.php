<?php

use App\Http\Controllers\Api\V1\Analytics\AccountReportScheduleController as C;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

// Account summary e-mails: report data, so dashboard viewers (same as analytics report schedules);
// owner/administrator always pass. Plan feature 'scheduled_reports' on every route.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:dashboard_viewer', EnsureEntitlement::class.':scheduled_reports'])
    ->prefix('account-report-schedules')->group(function () {
        Route::get('/', [C::class, 'index']);
        Route::post('/', [C::class, 'store']);
        Route::patch('{id}', [C::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [C::class, 'destroy'])->whereUuid('id');
    });
