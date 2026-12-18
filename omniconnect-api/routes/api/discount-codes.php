<?php

use App\Http\Controllers\Api\V1\Commerce\DiscountCodeController;
use Illuminate\Support\Facades\Route;

// Commerce → Discounts (automation managers). Agents make codes from a chat, so operators may create them.
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('discount-codes')->group(function () {
    Route::get('/', [DiscountCodeController::class, 'index']);
    Route::get('check', [DiscountCodeController::class, 'check']);
    Route::middleware('role:operator,broadcast_manager,automation_manager')->group(function () {
        Route::post('/', [DiscountCodeController::class, 'store']);
        Route::patch('{id}', [DiscountCodeController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [DiscountCodeController::class, 'destroy'])->whereUuid('id');
    });
});
