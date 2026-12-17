<?php

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\EmailChangeController;
use App\Http\Controllers\Api\V1\Auth\InvitationController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\Auth\SocialAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::get('config', [AuthController::class, 'config'])->middleware('throttle:60,1');

    Route::middleware('throttle:10,1')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('login-otp-request', [AuthController::class, 'loginOtpRequest']);
        Route::post('verify-otp-login', [AuthController::class, 'verifyOtpLogin']);
        Route::post('verify-2fa', [AuthController::class, 'verifyTwoFactor']);
        Route::post('resend-2fa-email', [AuthController::class, 'resendTwoFactorEmail']);
        Route::post('reset-password', [AuthController::class, 'resetPassword']);

        // Invitations + social sign-in
        Route::get('invitation', [InvitationController::class, 'show']);
        Route::post('invitation/accept', [InvitationController::class, 'accept']);
        Route::post('google', [SocialAuthController::class, 'google']);
        Route::post('facebook', [SocialAuthController::class, 'facebook']);
        Route::post('apple', [SocialAuthController::class, 'apple']);
        Route::post('apple/callback', [SocialAuthController::class, 'appleCallback']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('select-account', [AuthController::class, 'selectAccount']);
        Route::post('accounts', [AuthController::class, 'createAccount'])->middleware('throttle:5,1');
        Route::put('change-password', [AuthController::class, 'changePassword']);
        Route::post('change-email', [EmailChangeController::class, 'request'])->middleware('throttle:5,1');
        Route::post('change-email/confirm', [EmailChangeController::class, 'confirm'])->middleware('throttle:10,1');

        Route::get('sessions', [SessionController::class, 'index']);
        Route::post('sessions/revoke-others', [SessionController::class, 'revokeOthers']);
        Route::delete('sessions/{id}', [SessionController::class, 'destroy'])->whereNumber('id');
    });
});

Route::prefix('otp')->middleware('throttle:10,1')->group(function () {
    Route::get('is-email-verified', [OtpController::class, 'isEmailVerified']);
    Route::post('send', [OtpController::class, 'send']);
    Route::post('verify', [OtpController::class, 'verify']);
});
