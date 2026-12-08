<?php

use App\Http\Controllers\Api\V1\Analytics\AccountReportScheduleController as C;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

// Reference: any member (validateToken) + requireFeature('scheduled_reports') on every route.
Route::middleware(['auth:sanctum', 'business', 'business.required', EnsureEntitlement::class.':scheduled_reports'])
    ->prefix('account-report-schedules')->group(function () {
        Route::get('/', [C::class, 'index']);
        Route::post('/', [C::class, 'store']);
        Route::patch('{id}', [C::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [C::class, 'destroy'])->whereUuid('id');
    });
