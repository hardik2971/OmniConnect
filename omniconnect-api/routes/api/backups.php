<?php

use App\Http\Controllers\Api\V1\Backups\BackupController;
use Illuminate\Support\Facades\Route;

// Reference: checkRole([ADMINISTRATOR]) → owner/administrator only.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:administrator'])
    ->prefix('backups')->group(function () {
        Route::post('export', [BackupController::class, 'export']);
        Route::post('import', [BackupController::class, 'import']);
        Route::post('import-chat', [BackupController::class, 'importChat']);
    });
