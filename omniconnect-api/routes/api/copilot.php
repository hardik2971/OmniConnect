<?php

use App\Http\Controllers\Api\V1\AI\CopilotController;
use App\Http\Middleware\EnsureEntitlement;
use Illuminate\Support\Facades\Route;

// Open to every role: the answers only use areas the person's role can see.
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('copilot')->group(function () {
    Route::get('threads', [CopilotController::class, 'index']);
    Route::get('threads/{id}', [CopilotController::class, 'show'])->whereUuid('id');
    Route::delete('threads/{id}', [CopilotController::class, 'destroy'])->whereUuid('id');
    Route::post('messages', [CopilotController::class, 'ask'])->middleware([EnsureEntitlement::class.':access', 'throttle:15,1']);
});
