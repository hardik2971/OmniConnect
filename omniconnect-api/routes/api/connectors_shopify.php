<?php

use App\Http\Controllers\Api\V1\Shopify\ShopifyAddonController;
use App\Http\Controllers\Api\V1\Shopify\ShopifyComplianceController;
use App\Http\Controllers\Api\V1\Shopify\ShopifyController;
use Illuminate\Support\Facades\Route;

// Public Shopify entry points: OAuth (HMAC + signed state verified in the service) and
// webhooks (X-Shopify-Hmac-Sha256 verified in the controllers).
Route::prefix('connectors/shopify')->group(function () {
    Route::get('install', [ShopifyController::class, 'install']);
    Route::get('callback', [ShopifyController::class, 'callback']);
    Route::post('webhook', [ShopifyController::class, 'webhook']);
    Route::post('compliance/customers/data-request', [ShopifyComplianceController::class, 'customersDataRequest']);
    Route::post('compliance/customers/redact', [ShopifyComplianceController::class, 'customersRedact']);
    Route::post('compliance/shop/redact', [ShopifyComplianceController::class, 'shopRedact']);
});

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('connectors/shopify')->group(function () {
    Route::get('status', [ShopifyController::class, 'status']);
    // Store orders (customer details): Commerce = automation managers. Owner/administrator always pass.
    Route::middleware('role:automation_manager')->group(function () {
        Route::get('orders', [ShopifyController::class, 'orders']);
        Route::get('orders/sync', [ShopifyController::class, 'ordersSyncStatus']);
        Route::get('orders/{id}', [ShopifyController::class, 'showOrder'])->whereUuid('id');
    });
    Route::post('orders/{id}/fulfil', [ShopifyController::class, 'fulfilOrder'])->whereUuid('id')
        ->middleware(['role:automation_manager', 'throttle:30,1']);
    // Also Analytics → Cart recovery (dashboard viewers).
    Route::middleware('role:automation_manager,dashboard_viewer')->group(function () {
        Route::get('abandoned-checkouts', [ShopifyController::class, 'abandonedCheckouts']);
        Route::get('stats', [ShopifyController::class, 'stats']);
    });
    Route::get('products', [ShopifyController::class, 'products']);
    Route::get('settings', [ShopifyController::class, 'getSettings']);
    Route::get('templates', [ShopifyController::class, 'templates']);
    Route::get('automation-templates', [ShopifyController::class, 'automationTemplates']);
    Route::get('addon', [ShopifyAddonController::class, 'show']);

    // Copying past orders: the Commerce order pages (automation managers) have the button.
    Route::post('orders/sync', [ShopifyController::class, 'syncOrders'])->middleware(['role:automation_manager', 'throttle:10,1']);

    // Reference: checkRole([ADMINISTRATOR]) — owner/administrator only.
    Route::middleware('role:administrator')->group(function () {
        Route::get('connect', [ShopifyController::class, 'connect']);
        Route::get('reconnect', [ShopifyController::class, 'reconnect']);
        Route::post('claim', [ShopifyController::class, 'claim']);
        Route::post('disconnect', [ShopifyController::class, 'disconnect']);
        Route::post('products/sync', [ShopifyController::class, 'syncProducts'])->middleware('throttle:10,1');
        Route::put('settings', [ShopifyController::class, 'updateSettings']);
        Route::post('templates/provision', [ShopifyController::class, 'provisionTemplates']);
        Route::put('automation-templates', [ShopifyController::class, 'updateAutomationTemplates']);
        Route::post('addon', [ShopifyAddonController::class, 'start']);
        Route::post('addon/verify', [ShopifyAddonController::class, 'verify']);
        Route::post('addon/cancel', [ShopifyAddonController::class, 'cancel']);
    });
});
