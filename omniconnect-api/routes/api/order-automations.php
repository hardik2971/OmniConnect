<?php

use App\Http\Controllers\Api\V1\Commerce\OrderAutomationController;
use Illuminate\Support\Facades\Route;

// Commerce → Order automations (catalog order notifications + their WhatsApp templates). Commerce = automation managers.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('order-automations')->group(function () {
    Route::get('settings', [OrderAutomationController::class, 'settings']);
    Route::put('settings', [OrderAutomationController::class, 'updateSettings']);
    Route::get('templates', [OrderAutomationController::class, 'templates']);
    Route::post('templates/provision', [OrderAutomationController::class, 'provisionTemplates']);
    Route::get('automation-templates', [OrderAutomationController::class, 'automationTemplates']);
    Route::put('automation-templates', [OrderAutomationController::class, 'updateAutomationTemplates']);
});
