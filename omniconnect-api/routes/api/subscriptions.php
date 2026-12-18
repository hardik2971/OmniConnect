<?php

use App\Http\Controllers\Api\V1\Subscriptions\SubscriptionController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('subscriptions')->group(function () {
    // Public: gateway webhooks (signature-verified) and the plan catalogue.
    Route::post('webhook', [C::class, 'webhook']);
    Route::post('creem-webhook', [C::class, 'creemWebhook']);
    Route::get('plans', [C::class, 'plans']);

    Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
        // Any member: drives UI gating.
        Route::get('access', [C::class, 'access']);
        Route::get('entitlements', [C::class, 'entitlements']);
        Route::get('tiers', [C::class, 'tiers']);

        Route::middleware('role:billing_manager')->group(function () {
            Route::get('current', [C::class, 'current']);
            Route::get('usage', [C::class, 'usage']);
            Route::get('payment-method', [C::class, 'paymentMethod']);
            Route::get('payments', [C::class, 'payments']);
            Route::get('payments/{paymentId}/invoice-url', [C::class, 'invoiceUrl']);
            Route::get('payments/{paymentId}/invoice', [C::class, 'invoice']);
            Route::post('payments/{paymentId}/invoice/email', [C::class, 'emailInvoice'])->middleware('throttle:10,1');
            Route::get('creem-portal', [C::class, 'creemPortal']);
            Route::post('/', [C::class, 'store']);
            Route::get('change-preview', [C::class, 'changePreview']);
            Route::post('change', [C::class, 'change']);
            Route::post('change/cancel', [C::class, 'cancelPendingChange']);
            Route::post('cancel', [C::class, 'cancel']);
            Route::post('verify-payment', [C::class, 'verifyPayment']);
            Route::post('verify-creem-payment', [C::class, 'verifyCreemPayment']);
            Route::post('verify-shopify-payment', [C::class, 'verifyShopifyPayment']);
        });
    });
});
