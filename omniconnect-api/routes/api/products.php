<?php

use App\Http\Controllers\Api\V1\Commerce\ProductController;
use Illuminate\Support\Facades\Route;

// Commerce → Products. Reads stay open: the inbox's "send product" picker (operators) lists them.
// Changes are Commerce = automation managers (owner/administrator always pass).
Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('products')->group(function () {
    Route::get('/', [ProductController::class, 'index']);
    Route::get('{id}', [ProductController::class, 'show'])->whereUuid('id');
    Route::middleware('role:automation_manager')->group(function () {
        Route::post('/', [ProductController::class, 'store']);
        Route::post('catalog-sync', [ProductController::class, 'catalogSync']);
        Route::patch('{id}', [ProductController::class, 'update'])->whereUuid('id');
        Route::delete('{id}', [ProductController::class, 'destroy'])->whereUuid('id');
    });
});
