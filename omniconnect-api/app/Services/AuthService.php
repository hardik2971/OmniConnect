<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\User;
use App\Services\AI\AiImageService;
use App\Services\AI\AiProviderResolver;
use App\Services\AI\ClaudeClient;
use App\Services\Users\DefaultTeamService;
use App\Support\Timezones;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public const TRIAL_DAYS = 14;

    public const MAX_OWNED_WORKSPACES = 10;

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

            $business = $this->createBusiness($user, [
                'name' => $data['business_name'],
                'phone' => $data['phone_number'] ?? null,
                'industry' => $data['industry'] ?? null,
                'trial_ends_at' => now()->addDays(self::TRIAL_DAYS),
                'timezone' => Timezones::normalize($data['timezone'] ?? null) ?? 'Asia/Kolkata',
            ]);

            return [$user, $business];
        });
    }

    /**
     * Another workspace for someone who already has an account. One free trial per person: the new
     * workspace gets what is left of the trial they started with, and needs its own plan after that.
     *
     * @param  array{name: string, business_category?: ?string, team_size?: ?string, timezone?: ?string}  $data
     */
    public function createWorkspace(User $user, array $data): Business
    {
        return DB::transaction(function () use ($user, $data) {
            User::query()->lockForUpdate()->find($user->id);
            $owned = Business::withTrashed()->where('owner_user_id', $user->id)->get(['id', 'trial_ends_at', 'deleted_at']);
            if ($owned->whereNull('deleted_at')->count() >= self::MAX_OWNED_WORKSPACES) {
                throw ValidationException::withMessages(['name' => 'You can own up to '.self::MAX_OWNED_WORKSPACES.' workspaces.']);
            }
            $trialEndsAt = $owned->isEmpty() ? now()->addDays(self::TRIAL_DAYS) : ($owned->pluck('trial_ends_at')->filter()->min() ?? now());

            return $this->createBusiness($user, [
                'name' => $data['name'],
                'business_category' => $data['business_category'] ?? null,
                'team_size' => $data['team_size'] ?? null,
                'trial_ends_at' => $trialEndsAt,
                'timezone' => Timezones::normalize($data['timezone'] ?? null) ?? 'Asia/Kolkata',
            ]);
        });
    }

    /** The business, its owner's membership and the default "General" routing team. */
    private function createBusiness(User $user, array $attributes): Business
    {
        $business = Business::create($attributes + ['email' => $user->email, 'owner_user_id' => $user->id]);
        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'roles' => [Role::Owner->value],
            'accepted_at' => now(),
        ]);
        $user->update(['current_business_id' => $business->id]);
        app(DefaultTeamService::class)->ensure($business->id, $user->id);

        return $business;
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
            'user' => $user->only(['id', 'name', 'email', 'country_code', 'phone_number', 'avatar_url', 'language', 'is_email_verified', 'last_login_at']) + ['is_support_agent' => $user->isSupportAgent()],
            'business' => $membership?->business,
            'roles' => $membership?->roles ?? [],
            'features' => self::features($membership ? $businessId : null),
        ];
    }

    /**
     * Server capabilities the UI needs before calling an endpoint, so it can hide actions
     * that would return 501 (AI) or ask for a code the server can't send.
     *
     * @return array{ai_enabled: bool, ai_image_enabled: bool, signup_email_otp: bool}
     */
    public static function features(?string $businessId = null): array
    {
        return [
            // In a workspace: the platform's AI or the workspace's own AI key (Settings → AI providers).
            'ai_enabled' => $businessId ? app(AiProviderResolver::class)->resolve(null, $businessId) !== null : app(ClaudeClient::class)->isConfigured(),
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
