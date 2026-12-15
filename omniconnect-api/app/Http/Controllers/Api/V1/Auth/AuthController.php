<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Api\V1\Settings\WorkspaceController;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use App\Services\AuthService;
use App\Services\OtpService;
use App\Services\TwoFactorService;
use App\Support\ApiResponse;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private AuthService $auth, private OtpService $otp) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', Password::min(8)->letters()->numbers()],
            'business_name' => 'required|string|max:255',
            'country_code' => 'nullable|string|max:10',
            'phone_number' => 'nullable|string|max:20',
            'industry' => 'nullable|string|max:64',
            'timezone' => ['nullable', 'string', 'max:64', Timezones::rule()],
            'otp' => 'nullable|digits:6',
        ]);

        if (! empty($data['otp'])) {
            $this->otp->verify($data['email'], 'email_verification', $data['otp']);
            $data['is_email_verified'] = true;
        } elseif (AuthService::signupOtpRequired()) {
            throw ValidationException::withMessages(['otp' => 'Enter the 6-digit code we sent to your email.']);
        }

        [$user, $business] = $this->auth->register($data);

        return ApiResponse::created($this->auth->issueToken($user, $business->id, $request) + [
            'accounts' => $this->auth->accounts($user),
        ], 'Account created');
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'business_id' => 'nullable|uuid',
        ]);

        $user = User::where('email', strtolower($data['email']))->first();
        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        return $this->completeLogin($user, $request, $data['business_id'] ?? null);
    }

    /** Passwordless: email a login code. */
    public function loginOtpRequest(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email']);
        if (User::where('email', strtolower($data['email']))->where('is_active', true)->exists()) {
            $this->otp->send($data['email'], 'login');
        }

        return ApiResponse::success(null, 'If an account exists, a sign-in code has been sent.');
    }

    public function verifyOtpLogin(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'otp' => 'required|digits:6', 'business_id' => 'nullable|uuid']);
        $this->otp->verify($data['email'], 'login', $data['otp']);
        $user = User::where('email', strtolower($data['email']))->firstOrFail();

        return $this->completeLogin($user, $request, $data['business_id'] ?? null, skipTwoFactor: true);
    }

    public function verifyTwoFactor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge' => 'required_without:challenge_token|nullable|string',
            'challenge_token' => 'required_without:challenge|nullable|string',
            'code' => 'required_without:recovery_code|nullable|string|max:20',
            'recovery_code' => 'required_without:code|nullable|string|max:20',
        ]);
        $challenge = $this->readChallenge($data['challenge'] ?? $data['challenge_token']);
        $user = User::findOrFail($challenge['user_id']);
        $business = Business::findOrFail($challenge['business_id']);
        $twoFactor = app(TwoFactorService::class);
        $recovery = $data['recovery_code'] ?? (($twoFactor->looksLikeRecoveryCode($data['code'] ?? null)) ? $data['code'] : null);

        if ($recovery !== null) {
            // Single-use recovery code (issued when 2FA was turned on).
            if (! $twoFactor->consumeRecoveryCode($business, $recovery)) {
                throw ValidationException::withMessages(['code' => 'That recovery code is not valid or was already used.']);
            }
        } elseif ($business->two_factor_method === 'totp') {
            if (! app(TwoFactorService::class)->verifyTotp((string) $business->two_factor_secret, $data['code'])) {
                throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
            }
        } else {
            $this->otp->verify($user->email, 'two_factor_login', $data['code']);
        }

        return ApiResponse::success($this->auth->issueToken($user, $business->id, $request) + [
            'accounts' => $this->auth->accounts($user),
        ], 'Signed in');
    }

    public function resendTwoFactorEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge' => 'required_without:challenge_token|nullable|string',
            'challenge_token' => 'required_without:challenge|nullable|string',
        ]);
        $challenge = $this->readChallenge($data['challenge'] ?? $data['challenge_token']);
        $this->otp->send(User::findOrFail($challenge['user_id'])->email, 'two_factor_login');

        return ApiResponse::success(null, 'A new code has been sent.');
    }

    /** Another workspace, owned by the signed-in person, who is switched to it. The old token stops working. */
    public function createAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'business_category' => ['nullable', Rule::in(WorkspaceController::CATEGORIES)],
            'team_size' => ['nullable', Rule::in(WorkspaceController::TEAM_SIZES)],
            'timezone' => ['nullable', 'string', 'max:64', Timezones::rule()],
        ]);
        $user = $request->user();
        $business = $this->auth->createWorkspace($user, ['name' => trim($data['name'])] + $data);
        $user->currentAccessToken()?->delete();

        return ApiResponse::created($this->auth->issueToken($user, $business->id, $request) + [
            'accounts' => $this->auth->accounts($user),
        ], 'Workspace created');
    }

    public function selectAccount(Request $request): JsonResponse
    {
        $data = $request->validate(['business_id' => 'required|uuid']);
        $user = $request->user();
        $membership = $user->membership($data['business_id']);
        if (! $membership || ! $membership->is_active || ! $membership->accepted_at) {
            return ApiResponse::error('You do not have access to this business.', 403);
        }

        // A workspace with two-step verification asks for its code, as it does at sign-in. The old token stays until then.
        if ($membership->business?->two_factor_enabled) {
            return $this->completeLogin($user, $request, $data['business_id']);
        }

        $user->currentAccessToken()?->delete();

        return ApiResponse::success($this->auth->issueToken($user, $data['business_id'], $request) + [
            'accounts' => $this->auth->accounts($user),
        ], 'Business switched');
    }

    /** Public: server capabilities the sign-up and app screens adapt to (no auth). */
    public function config(): JsonResponse
    {
        return ApiResponse::success(AuthService::features());
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success($this->auth->profile($user, $user->currentAccessToken()->business_id ?? null) + [
            'accounts' => $this->auth->accounts($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::success(null, 'Signed out');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'otp' => 'required|digits:6',
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);
        $this->otp->verify($data['email'], 'password_reset', $data['otp']);

        $user = User::where('email', strtolower($data['email']))->firstOrFail();
        $user->forceFill(['password' => $data['password'], 'tokens_invalidated_at' => now()])->save();
        $user->tokens()->delete();

        return ApiResponse::success(null, 'Password updated. Please sign in.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Your current password is incorrect.']);
        }

        $user->forceFill(['password' => $data['password']])->save();
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return ApiResponse::success(null, 'Password changed');
    }

    private function completeLogin(User $user, Request $request, ?string $businessId, bool $skipTwoFactor = false): JsonResponse
    {
        if (! $user->is_active) {
            return ApiResponse::error('Your account is disabled.', 403);
        }

        $requested = $businessId;
        $accounts = $this->auth->accounts($user);
        $ids = array_column($accounts, 'business_id');
        $businessId = in_array($businessId, $ids, true) ? $businessId
            : (in_array($user->current_business_id, $ids, true) ? $user->current_business_id : ($ids[0] ?? null));

        $business = $businessId ? Business::find($businessId) : null;
        if (! $skipTwoFactor && $business?->two_factor_enabled) {
            if ($business->two_factor_method !== 'totp') {
                $this->otp->send($user->email, 'two_factor_login');
            }

            $method = $business->two_factor_method ?? 'email';
            $challenge = Crypt::encryptString(json_encode([
                'user_id' => $user->id, 'business_id' => $business->id, 'exp' => now()->addMinutes(10)->timestamp,
            ]));

            // Both key styles: `challenge`/`method` (original) and `challenge_token`/`two_factor_method` (web UI).
            return ApiResponse::success([
                'requires_2fa' => true,
                'method' => $method,
                'two_factor_method' => $method,
                'challenge' => $challenge,
                'challenge_token' => $challenge,
            ], 'Two-step verification required');
        }

        // Several businesses and none requested: sign in to the default one but let the UI offer the picker.
        return ApiResponse::success($this->auth->issueToken($user, $businessId, $request) + [
            'requires_2fa' => false,
            'requires_account_selection' => $requested === null && count($accounts) > 1,
            'accounts' => $accounts,
        ], 'Signed in');
    }

    private function readChallenge(string $challenge): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($challenge), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['challenge' => 'Invalid verification session. Sign in again.']);
        }
        if (($payload['exp'] ?? 0) < now()->timestamp) {
            throw ValidationException::withMessages(['challenge' => 'Verification session expired. Sign in again.']);
        }

        return $payload;
    }
}
