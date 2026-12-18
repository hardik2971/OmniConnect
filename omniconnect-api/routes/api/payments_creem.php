<?php

use App\Http\Controllers\Api\V1\Commerce\CreemPaymentController;
use Illuminate\Support\Facades\Route;

// Commerce → Payments (creem, merchant-owned). Transaction {id} is the provider's payment id, not a UUID.
// Payment links, refunds and the payment log are the Commerce pages: automation managers (owner/administrator always pass).
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('payments/creem')->group(function () {
    Route::get('summary', [CreemPaymentController::class, 'summary']);
    Route::get('requests', [CreemPaymentController::class, 'index']);
    Route::post('requests', [CreemPaymentController::class, 'store']);
    Route::get('transactions', [CreemPaymentController::class, 'transactions']);
    Route::post('transactions/{id}/refund', [CreemPaymentController::class, 'refund'])->where('id', '[A-Za-z0-9_\-]+');
    Route::get('requests/{id}', [CreemPaymentController::class, 'show'])->whereUuid('id');
    Route::patch('requests/{id}', [CreemPaymentController::class, 'update'])->whereUuid('id');
    Route::get('requests/{id}/qr', [CreemPaymentController::class, 'qr'])->whereUuid('id');
    Route::post('requests/{id}/send', [CreemPaymentController::class, 'send'])->whereUuid('id');
    Route::post('requests/{id}/close', [CreemPaymentController::class, 'close'])->whereUuid('id');
    Route::post('requests/{id}/refresh', [CreemPaymentController::class, 'refresh'])->whereUuid('id');
});
