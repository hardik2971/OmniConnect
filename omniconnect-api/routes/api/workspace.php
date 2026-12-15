<?php

use App\Http\Controllers\Api\V1\Settings\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('settings/workspace')->group(function () {
    Route::get('/', [WorkspaceController::class, 'show']);
    Route::patch('/', [WorkspaceController::class, 'update'])->middleware('role:administrator');
});
