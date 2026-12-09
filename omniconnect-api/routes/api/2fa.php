<?php

use App\Http\Controllers\Api\V1\Users\TwoFactorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('2fa')->group(function () {
    Route::get('status', [TwoFactorController::class, 'status']);
    Route::middleware(['role:administrator', 'throttle:20,1'])->group(function () {
        Route::post('send-email-otp', [TwoFactorController::class, 'sendEmailOtp']);
        Route::post('preverify-email', [TwoFactorController::class, 'preverifyEmail']);
        Route::post('verify-email-otp', [TwoFactorController::class, 'verifyEmailOtp']);
        Route::post('setup-totp', [TwoFactorController::class, 'setupTotp']);
        Route::post('verify-totp', [TwoFactorController::class, 'verifyTotp']);
        Route::post('disable', [TwoFactorController::class, 'disable']);
        Route::post('recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes']);
    });
});
