<?php

namespace App\Http\Controllers\Api\V1\Users;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\OtpService;
use App\Services\Payments\QrPoster;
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
 * Enabling issues single-use recovery codes (returned once as `recovery_codes`); they are accepted
 * at sign-in, to turn 2FA off and to regenerate the set.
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
            'recovery_codes_remaining' => $b->two_factor_enabled ? $this->totp->remainingRecoveryCodes($b) : 0,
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
        $b = $this->business();
        $b->update(['two_factor_enabled' => true, 'two_factor_method' => 'email']);

        return ApiResponse::success([
            'enabled' => true, 'method' => 'email', 'recovery_codes' => $this->totp->issueRecoveryCodes($b),
        ], 'Two-step verification enabled');
    }

    public function setupTotp(Request $request): JsonResponse
    {
        $b = $this->business();
        $secret = $this->totp->generateSecret();
        Cache::put($this->totpKey($request), $secret, now()->addMinutes(15));

        $url = $this->totp->otpauthUrl($secret, $b->name.' ('.$request->user()->email.')', (string) config('app.name'));

        return ApiResponse::success([
            'secret' => $secret,
            'otpauth_url' => $url,
            // The otpauth:// URI as a scannable SVG QR code (data URI), so the screen needs no QR library.
            'qr_code' => 'data:image/svg+xml;base64,'.base64_encode(QrPoster::qrSvg($url, 6)),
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
        $b = $this->business();
        $b->update(['two_factor_enabled' => true, 'two_factor_method' => 'totp', 'two_factor_secret' => $secret]);

        return ApiResponse::success([
            'enabled' => true, 'method' => 'totp', 'recovery_codes' => $this->totp->issueRecoveryCodes($b),
        ], 'Two-step verification enabled');
    }

    /** POST /2fa/disable {code} — a current verification code (email OTP from send-email-otp, or TOTP) or a recovery code. */
    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:20']);
        $b = $this->business();
        if (! $b->two_factor_enabled) {
            return ApiResponse::success(['enabled' => false], 'Two-step verification is already off');
        }
        $this->assertSecondFactor($request, $b, $data['code']);
        $b->update(['two_factor_enabled' => false, 'two_factor_method' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null]);

        return ApiResponse::success(['enabled' => false], 'Two-step verification disabled');
    }

    /** POST /2fa/recovery-codes {code} — replaces the recovery codes after confirming a current code. */
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:20']);
        $b = $this->business();
        if (! $b->two_factor_enabled) {
            throw ValidationException::withMessages(['code' => 'Turn on two-step verification first.']);
        }
        $this->assertSecondFactor($request, $b, $data['code']);

        return ApiResponse::success(['recovery_codes' => $this->totp->issueRecoveryCodes($b)], 'New recovery codes generated');
    }

    private function assertSecondFactor(Request $request, Business $b, string $code): void
    {
        $code = trim($code);
        if ($this->totp->looksLikeRecoveryCode($code)) {
            if (! $this->totp->consumeRecoveryCode($b, $code)) {
                throw ValidationException::withMessages(['code' => 'That recovery code is not valid or was already used.']);
            }

            return;
        }
        if (! preg_match('/^\d{6}$/', $code)) {
            throw ValidationException::withMessages(['code' => 'Enter the 6-digit code or a recovery code.']);
        }
        if ($b->two_factor_method === 'totp') {
            if (! $this->totp->verifyTotp((string) $b->two_factor_secret, $code)) {
                throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
            }
        } else {
            $this->otp->verify($request->user()->email, self::PURPOSE, $code);
        }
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
