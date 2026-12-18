<?php

use App\Http\Controllers\Api\V1\Commerce\AllOrdersController;
use Illuminate\Support\Facades\Route;

// Commerce → Orders: our own orders, Shopify and WooCommerce in one list (read only). Commerce = automation managers.
Route::middleware(['auth:sanctum', 'business', 'business.required', 'role:automation_manager'])->get('orders/all', [AllOrdersController::class, 'index']);
