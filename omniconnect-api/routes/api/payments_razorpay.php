<?php

use App\Http\Controllers\Api\V1\Commerce\RazorpayPaymentController;
use Illuminate\Support\Facades\Route;

// Commerce → Payments (razorpay, merchant-owned). Transaction {id} is the provider's payment id, not a UUID.
// Payment links, refunds and the payment log are the Commerce pages: automation managers (owner/administrator always pass).
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->prefix('payments/razorpay')->group(function () {
    Route::get('summary', [RazorpayPaymentController::class, 'summary']);
    Route::get('requests', [RazorpayPaymentController::class, 'index']);
    Route::post('requests', [RazorpayPaymentController::class, 'store']);
    Route::get('transactions', [RazorpayPaymentController::class, 'transactions']);
    Route::post('transactions/{id}/refund', [RazorpayPaymentController::class, 'refund'])->where('id', '[A-Za-z0-9_\-]+');
    Route::get('requests/{id}', [RazorpayPaymentController::class, 'show'])->whereUuid('id');
    Route::patch('requests/{id}', [RazorpayPaymentController::class, 'update'])->whereUuid('id');
    Route::get('requests/{id}/qr', [RazorpayPaymentController::class, 'qr'])->whereUuid('id');
    Route::post('requests/{id}/send', [RazorpayPaymentController::class, 'send'])->whereUuid('id');
    Route::post('requests/{id}/close', [RazorpayPaymentController::class, 'close'])->whereUuid('id');
    Route::post('requests/{id}/refresh', [RazorpayPaymentController::class, 'refresh'])->whereUuid('id');
});
