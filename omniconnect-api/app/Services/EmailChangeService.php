<?php

namespace App\Services;

use App\Mail\EmailChangedMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * A person changes their own sign-in email: the current password proves it is them, a code sent to the new
 * address proves they own it, and the old address is told afterwards. Signed-in sessions keep working.
 */
class EmailChangeService
{
    public const PURPOSE = 'email_change';

    public function __construct(private OtpService $otp) {}

    public function request(User $user, string $email, string $password): string
    {
        $email = strtolower(trim($email));
        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Your current password is incorrect.']);
        }
        if ($email === strtolower((string) $user->email)) {
            throw ValidationException::withMessages(['email' => 'This is already your sign-in email.']);
        }
        $this->ensureFree($email, $user);

        $this->otp->send($email, self::PURPOSE);
        // The code only works for the person who asked for it, and only for this address.
        Cache::put($this->key($user), $email, now()->addMinutes(OtpService::TTL_MINUTES));
        Cache::put($this->ownerKey($email), $user->id, now()->addMinutes(OtpService::TTL_MINUTES));

        return $email;
    }

    public function confirm(User $user, string $code): User
    {
        $email = (string) Cache::get($this->key($user), '');
        if ($email === '' || Cache::get($this->ownerKey($email)) !== $user->id) {
            throw ValidationException::withMessages(['otp' => 'The code has expired. Request a new one.']);
        }
        $this->otp->verify($email, self::PURPOSE, $code);
        $this->ensureFree($email, $user);

        $old = (string) $user->email;
        DB::transaction(function () use ($user, $email) {
            $user->forceFill(['email' => $email, 'is_email_verified' => true, 'email_verified_at' => now()])->save();
        });
        Cache::forget($this->key($user));
        Cache::forget($this->ownerKey($email));

        try {
            Mail::to($old)->send(new EmailChangedMail($user->name, $email));
        } catch (\Throwable $e) {
            Log::warning('The notice about a changed sign-in email could not be sent', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }

        return $user->refresh();
    }

    private function ensureFree(string $email, User $user): void
    {
        if (User::whereRaw('LOWER(email) = ?', [$email])->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'Another account already uses this email.']);
        }
    }

    private function key(User $user): string
    {
        return 'email-change:'.$user->id;
    }

    private function ownerKey(string $email): string
    {
        return 'email-change-owner:'.sha1($email);
    }
}
