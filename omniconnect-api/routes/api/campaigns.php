<?php

use App\Http\Controllers\Api\V1\Campaigns\CampaignController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('campaigns')->group(function () {
    Route::get('overview/limits', [CampaignController::class, 'limits']);
    Route::get('channels', [CampaignController::class, 'channels']);
    Route::get('overview/stats', [CampaignController::class, 'stats']);
    Route::get('/', [CampaignController::class, 'index']);
    Route::get('{id}', [CampaignController::class, 'show'])->whereUuid('id');
    // Recipient phone numbers: only the Campaigns pages (broadcast managers; owner/administrator always pass).
    Route::get('export', [CampaignController::class, 'export'])->middleware('role:broadcast_manager');
    Route::get('{id}/recipients', [CampaignController::class, 'recipients'])->whereUuid('id')->middleware('role:broadcast_manager');

    Route::middleware('role:broadcast_manager')->group(function () {
        Route::post('/', [CampaignController::class, 'store']);
        Route::post('audience/counts', [CampaignController::class, 'audienceCounts']);
        Route::post('audience/invalid-contacts', [CampaignController::class, 'audienceInvalidContacts']);
        Route::patch('{id}', [CampaignController::class, 'update'])->whereUuid('id');
        Route::post('{id}/schedule', [CampaignController::class, 'schedule'])->whereUuid('id');
        Route::post('{id}/send-now', [CampaignController::class, 'sendNow'])->whereUuid('id');
        Route::post('{id}/unschedule', [CampaignController::class, 'unschedule'])->whereUuid('id');
        Route::post('{id}/recipients/resend-failed', [CampaignController::class, 'resendFailed'])->whereUuid('id');
        Route::post('{id}/recipients/{contactId}/resend', [CampaignController::class, 'resendRecipient'])->whereUuid('id')->whereUuid('contactId');
        Route::delete('{id}', [CampaignController::class, 'destroy'])->whereUuid('id');
    });
});
