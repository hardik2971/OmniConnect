<?php

use App\Http\Controllers\Api\V1\Bot\ChatbotTemplateController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('chatbot-templates')->group(function () {
    Route::get('/', [ChatbotTemplateController::class, 'index']);
});
