<?php

use App\Http\Controllers\Api\V1\Campaigns\CampaignSimulationController;
use Illuminate\Support\Facades\Route;

// Diagnostics only — refused in production by the controller.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:broadcast_manager,developer'])->prefix('campaign-simulation')->group(function () {
    Route::get('/', [CampaignSimulationController::class, 'index']);
    Route::get('runs/{id}', [CampaignSimulationController::class, 'show'])->whereUuid('id');
    Route::post('runs', [CampaignSimulationController::class, 'store']);
});
