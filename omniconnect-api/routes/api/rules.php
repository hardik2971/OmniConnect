<?php

use App\Http\Controllers\Api\V1\Automation\RuleController;
use Illuminate\Support\Facades\Route;

// Rules are the Automation module (rbac.ts): automation managers; owner/administrator always pass.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('rules')->group(function () {
    Route::get('/', [RuleController::class, 'index']);
    Route::get('{ruleId}', [RuleController::class, 'show'])->whereUuid('ruleId');
    Route::patch('{ruleId}/toggle', [RuleController::class, 'toggle'])->whereUuid('ruleId');
    Route::patch('{ruleId}', [RuleController::class, 'update'])->whereUuid('ruleId');
    Route::post('/', [RuleController::class, 'store']);
    Route::post('{ruleId}/duplicate', [RuleController::class, 'duplicate'])->whereUuid('ruleId');
    Route::delete('{ruleId}', [RuleController::class, 'destroy'])->whereUuid('ruleId');
});
