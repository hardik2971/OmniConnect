<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailChangeService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /auth/change-email — a person changes their own sign-in email. */
class EmailChangeController extends Controller
{
    public function __construct(private EmailChangeService $emails) {}

    /** Step 1: current password + new address → a code goes to the new address. */
    public function request(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'current_password' => 'required|string|max:255']);
        $email = $this->emails->request($request->user(), $data['email'], $data['current_password']);

        return ApiResponse::success(['email' => $email], 'We sent a code to the new address');
    }

    /** Step 2: the code from the new address → the email changes. */
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['otp' => 'required|digits:6']);
        $user = $this->emails->confirm($request->user(), $data['otp']);

        return ApiResponse::success(['email' => $user->email], 'Sign-in email changed');
    }
}
