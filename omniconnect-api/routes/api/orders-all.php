<?php

use App\Http\Controllers\Api\V1\Commerce\AllOrdersController;
use Illuminate\Support\Facades\Route;

// Commerce → Orders: our own orders, Shopify and WooCommerce in one list (read only).
Route::middleware(['auth:sanctum', 'business', 'business.required'])->get('orders/all', [AllOrdersController::class, 'index']);
