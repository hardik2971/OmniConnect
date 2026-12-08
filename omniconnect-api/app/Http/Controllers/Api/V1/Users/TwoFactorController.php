<?php

namespace App\Http\Controllers\Api\V1\Users;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\OtpService;
use App\Services\TwoFactorService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * /2fa — business-level two-step verification (applies to every member's sign-in).
 * Methods: email (OTP to the member's inbox) or totp (authenticator app; one shared business secret).
 */
class TwoFactorController extends Controller
{
    private const PURPOSE = 'two_factor_setup';

    public function __construct(private OtpService $otp, private TwoFactorService $totp) {}

    public function status(): JsonResponse
    {
        $b = $this->business();

        return ApiResponse::success([
            'enabled' => (bool) $b->two_factor_enabled,
            'method' => $b->two_factor_enabled ? ($b->two_factor_method ?? 'email') : null,
            'has_totp' => (bool) $b->two_factor_secret,
        ]);
    }

    public function sendEmailOtp(Request $request): JsonResponse
    {
        $this->otp->send($request->user()->email, self::PURPOSE);

        return ApiResponse::success(['email' => $request->user()->email], 'Verification code sent');
    }

    /** Checks the emailed code without enabling anything yet (lets the UI confirm before switching). */
    public function preverifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $this->otp->verify($request->user()->email, self::PURPOSE, $data['code']);
        Cache::put($this->preKey($request), true, now()->addMinutes(10));

        return ApiResponse::success(['verified' => true], 'Email verified');
    }

    public function verifyEmailOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'nullable|digits:6']);
        if (! Cache::pull($this->preKey($request))) {
            if (empty($data['code'])) {
                throw ValidationException::withMessages(['code' => 'Enter the code we emailed you.']);
            }
            $this->otp->verify($request->user()->email, self::PURPOSE, $data['code']);
        }
        $this->business()->update(['two_factor_enabled' => true, 'two_factor_method' => 'email']);

        return ApiResponse::success(['enabled' => true, 'method' => 'email'], 'Two-step verification enabled');
    }

    public function setupTotp(Request $request): JsonResponse
    {
        $b = $this->business();
        $secret = $this->totp->generateSecret();
        Cache::put($this->totpKey($request), $secret, now()->addMinutes(15));

        return ApiResponse::success([
            'secret' => $secret,
            'otpauth_url' => $this->totp->otpauthUrl($secret, $b->name.' ('.$request->user()->email.')', (string) config('app.name')),
        ], 'Scan the code with your authenticator app');
    }

    public function verifyTotp(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $secret = Cache::get($this->totpKey($request));
        if (! $secret) {
            throw ValidationException::withMessages(['code' => 'Setup expired. Start again.']);
        }
        if (! $this->totp->verifyTotp($secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
        }
        Cache::forget($this->totpKey($request));
        $this->business()->update(['two_factor_enabled' => true, 'two_factor_method' => 'totp', 'two_factor_secret' => $secret]);

        return ApiResponse::success(['enabled' => true, 'method' => 'totp'], 'Two-step verification enabled');
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $b = $this->business();
        if (! $b->two_factor_enabled) {
            return ApiResponse::success(['enabled' => false], 'Two-step verification is already off');
        }
        if ($b->two_factor_method === 'totp') {
            if (! $this->totp->verifyTotp((string) $b->two_factor_secret, $data['code'])) {
                throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
            }
        } else {
            $this->otp->verify($request->user()->email, self::PURPOSE, $data['code']);
        }
        $b->update(['two_factor_enabled' => false, 'two_factor_method' => null, 'two_factor_secret' => null]);

        return ApiResponse::success(['enabled' => false], 'Two-step verification disabled');
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }

    private function preKey(Request $request): string
    {
        return '2fa_pre:'.Tenant::idOrFail().':'.$request->user()->id;
    }

    private function totpKey(Request $request): string
    {
        return '2fa_totp:'.Tenant::idOrFail().':'.$request->user()->id;
    }
}
