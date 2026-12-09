<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\User;
use App\Services\AI\AiImageService;
use App\Services\AI\ClaudeClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthService
{
    /** Creates the user, their first business and the owner membership. */
    public function register(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'country_code' => $data['country_code'] ?? null,
                'phone_number' => $data['phone_number'] ?? null,
                'is_email_verified' => (bool) ($data['is_email_verified'] ?? false),
            ]);

            $business = Business::create([
                'name' => $data['business_name'],
                'email' => $user->email,
                'phone' => $data['phone_number'] ?? null,
                'industry' => $data['industry'] ?? null,
                'owner_user_id' => $user->id,
                'trial_ends_at' => now()->addDays(14),
                'timezone' => $data['timezone'] ?? 'Asia/Kolkata',
            ]);

            BusinessUser::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'roles' => [Role::Owner->value],
                'accepted_at' => now(),
            ]);

            $user->update(['current_business_id' => $business->id]);

            // Default "General" routing team, with the owner as its first member.
            app(\App\Services\Users\DefaultTeamService::class)->ensure($business->id, $user->id);

            return [$user, $business];
        });
    }

    /** Active memberships for the account picker. */
    public function accounts(User $user): array
    {
        return BusinessUser::with('business')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereNotNull('accepted_at')
            ->get()
            ->filter(fn (BusinessUser $m) => $m->business && $m->business->is_active)
            ->map(fn (BusinessUser $m) => [
                'business_id' => $m->business_id,
                'business_code' => $m->business->business_code,
                'name' => $m->business->name,
                'logo_url' => $m->business->logo_url,
                'roles' => $m->roles,
            ])
            ->values()
            ->all();
    }

    /** Issues a Sanctum token bound to a business and returns the standard auth payload. */
    public function issueToken(User $user, ?string $businessId, Request $request): array
    {
        $result = $user->createToken('omniconnect', ['*'], now()->addDays((int) config('sanctum.expiration_days', 30)));
        $result->accessToken->forceFill([
            'business_id' => $businessId,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 512),
        ])->save();

        $user->forceFill(['last_login_at' => now(), 'current_business_id' => $businessId ?? $user->current_business_id])->save();

        return ['token' => $result->plainTextToken] + $this->profile($user, $businessId);
    }

    public function profile(User $user, ?string $businessId): array
    {
        $membership = $businessId ? $user->membership($businessId) : null;

        return [
            'user' => $user->only(['id', 'name', 'email', 'country_code', 'phone_number', 'avatar_url', 'language', 'is_email_verified', 'last_login_at']),
            'business' => $membership?->business,
            'roles' => $membership?->roles ?? [],
            'features' => self::features(),
        ];
    }

    /**
     * Server capabilities the UI needs before calling an endpoint, so it can hide actions
     * that would return 501 (AI) or ask for a code the server can't send.
     *
     * @return array{ai_enabled: bool, ai_image_enabled: bool, signup_email_otp: bool}
     */
    public static function features(): array
    {
        return [
            'ai_enabled' => app(ClaudeClient::class)->isConfigured(),
            'ai_image_enabled' => AiImageService::isConfigured(),
            'signup_email_otp' => self::signupOtpRequired(),
        ];
    }

    /**
     * Whether sign-up must verify the e-mail with a 6-digit code first. SIGNUP_EMAIL_OTP=true|false
     * decides; when it is unset the step is on only if a real mailer is configured (not `log`/`array`),
     * so a server without mail keeps working.
     */
    public static function signupOtpRequired(): bool
    {
        $configured = config('services.auth.signup_email_otp');
        if ($configured !== null && $configured !== '') {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        return ! in_array((string) config('mail.default'), ['log', 'array', ''], true);
    }
}
