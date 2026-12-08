<?php

namespace App\Services;

use App\Mail\OtpMail;
use App\Models\Otp;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class OtpService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_COOLDOWN_SECONDS = 30;

    public function send(string $email, string $purpose): void
    {
        $email = strtolower(trim($email));
        $latest = Otp::where('email', $email)->where('purpose', $purpose)->latest()->first();
        if ($latest && $latest->created_at->gt(now()->subSeconds(self::RESEND_COOLDOWN_SECONDS))) {
            throw ValidationException::withMessages(['email' => 'Please wait a few seconds before requesting another code.']);
        }

        Otp::where('email', $email)->where('purpose', $purpose)->whereNull('consumed_at')->update(['consumed_at' => now()]);

        $code = (string) random_int(100000, 999999);
        Otp::create([
            'email' => $email,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        try {
            Mail::to($email)->send(new OtpMail($code, $purpose, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            Log::error('OTP mail failed', ['email' => $email, 'purpose' => $purpose, 'error' => $e->getMessage()]);
            throw ValidationException::withMessages(['email' => 'We could not send the code. Please try again.']);
        }
    }

    /** Verifies and consumes the code; throws a 422 on failure. */
    public function verify(string $email, string $purpose, string $code): void
    {
        $otp = Otp::where('email', strtolower(trim($email)))
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->latest()
            ->first();

        if (! $otp || $otp->expires_at->isPast()) {
            throw ValidationException::withMessages(['otp' => 'The code has expired. Request a new one.']);
        }
        if ($otp->attempts >= self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages(['otp' => 'Too many attempts. Request a new code.']);
        }
        if (! Hash::check($code, $otp->code_hash)) {
            $otp->increment('attempts');
            throw ValidationException::withMessages(['otp' => 'The code is incorrect.']);
        }

        $otp->update(['consumed_at' => now()]);
    }
}
