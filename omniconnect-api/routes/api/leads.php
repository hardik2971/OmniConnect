<?php

use App\Http\Controllers\Api\V1\Contacts\AdLeadController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:contact_manager,operator'])->prefix('leads')->group(function () {
    Route::get('/', [AdLeadController::class, 'index']);
    Route::get('export', [AdLeadController::class, 'export'])->middleware('throttle:20,1');
});
