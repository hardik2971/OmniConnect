<?php

use App\Http\Controllers\Api\V1\Commerce\OrderController;
use Illuminate\Support\Facades\Route;

// Commerce → Orders (catalog orders received over WhatsApp). Only the Commerce pages use these: automation managers.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('orders')->group(function () {
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/', [OrderController::class, 'store']);
    Route::post('export', [OrderController::class, 'export']);
    Route::get('{id}', [OrderController::class, 'show'])->whereUuid('id');
    Route::patch('{id}/status', [OrderController::class, 'updateStatus'])->whereUuid('id');
    Route::post('{id}/payment-request', [OrderController::class, 'paymentRequest'])->whereUuid('id');
    Route::post('{id}/refresh-payment', [OrderController::class, 'refreshPayment'])->whereUuid('id');
    Route::post('{id}/refund', [OrderController::class, 'refund'])->whereUuid('id');
    Route::post('{id}/cod-collected', [OrderController::class, 'codCollected'])->whereUuid('id');
});
