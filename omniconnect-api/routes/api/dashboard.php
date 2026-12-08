<?php

use App\Http\Controllers\Api\V1\Analytics\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:dashboard_viewer'])
    ->prefix('dashboard')->group(function () {
        Route::get('overview', [DashboardController::class, 'overview']);
    });
