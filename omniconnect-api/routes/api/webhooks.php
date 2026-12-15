<?php

use App\Http\Controllers\Api\V1\Webhooks\ChannelWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/* Meta WhatsApp Cloud API webhook (public; authenticated by verify token / X-Hub-Signature-256). */
Route::prefix('webhooks')->group(function () {
    Route::get('whatsapp', [WhatsAppWebhookController::class, 'verify']);
    Route::post('whatsapp', [WhatsAppWebhookController::class, 'receive']);
    // Messenger and Instagram: same verify token and app secret as WhatsApp.
    Route::get('meta', [WhatsAppWebhookController::class, 'verify']);
    Route::post('meta', [ChannelWebhookController::class, 'meta']);
    Route::post('channels/{id}', [ChannelWebhookController::class, 'receive'])->whereUuid('id');
});
