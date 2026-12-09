<?php

use App\Http\Controllers\Api\V1\Commerce\ProductController;
use Illuminate\Support\Facades\Route;

// Commerce → Products (reference product.routes: validateToken only).
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('products')->group(function () {
    Route::get('/', [ProductController::class, 'index']);
    Route::post('/', [ProductController::class, 'store']);
    Route::post('catalog-sync', [ProductController::class, 'catalogSync']);
    Route::get('{id}', [ProductController::class, 'show'])->whereUuid('id');
    Route::patch('{id}', [ProductController::class, 'update'])->whereUuid('id');
    Route::delete('{id}', [ProductController::class, 'destroy'])->whereUuid('id');
});
