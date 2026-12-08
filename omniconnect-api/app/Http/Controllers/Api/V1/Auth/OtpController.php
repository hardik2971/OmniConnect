<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OtpService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OtpController extends Controller
{
    public function __construct(private OtpService $otp) {}

    public function isEmailVerified(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email']);
        $user = User::where('email', strtolower($data['email']))->first();

        return ApiResponse::success(['exists' => (bool) $user, 'is_email_verified' => (bool) $user?->is_email_verified]);
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'purpose' => 'required|in:email_verification,password_reset',
        ]);

        $exists = User::where('email', strtolower($data['email']))->exists();
        if ($data['purpose'] === 'email_verification' && $exists) {
            return ApiResponse::error('An account with this email already exists.', 409);
        }
        if ($data['purpose'] === 'password_reset' && ! $exists) {
            // Do not reveal whether the account exists.
            return ApiResponse::success(null, 'If an account exists, a code has been sent.');
        }

        $this->otp->send($data['email'], $data['purpose']);

        return ApiResponse::success(null, 'Code sent');
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'purpose' => 'required|in:email_verification',
            'otp' => 'required|digits:6',
        ]);
        $this->otp->verify($data['email'], $data['purpose'], $data['otp']);
        User::where('email', strtolower($data['email']))->update(['is_email_verified' => true, 'email_verified_at' => now()]);

        return ApiResponse::success(['verified' => true], 'Email verified');
    }
}
