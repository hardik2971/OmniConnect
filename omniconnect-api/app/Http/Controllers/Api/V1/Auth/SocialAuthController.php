<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\ServiceUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use App\Services\AuthService;
use App\Services\OtpService;
use App\Support\ApiResponse;
use App\Support\Jwt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Social sign-in (Google, Facebook, Apple). The provider token is verified against the provider; an existing
 * account (by provider id, then verified email) is signed in, otherwise an account + business is created.
 * Business-level two-step verification still applies.
 */
class SocialAuthController extends Controller
{
    public function __construct(private AuthService $auth, private OtpService $otp) {}

    public function google(Request $request): JsonResponse
    {
        $data = $request->validate([
            'credential' => 'required_without_all:id_token,access_token|nullable|string',
            'id_token' => 'nullable|string',
            'access_token' => 'nullable|string',
            'business_name' => 'nullable|string|max:255',
            'business_id' => 'nullable|uuid',
        ]);
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '') {
            throw new ServiceUnavailableException('Google sign-in is not configured (GOOGLE_CLIENT_ID).');
        }

        $idToken = $data['credential'] ?? $data['id_token'] ?? null;
        if ($idToken) {
            $res = Http::timeout(15)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $idToken]);
            $info = $res->json() ?? [];
            if ($res->failed() || ($info['aud'] ?? null) !== $clientId || ! in_array($info['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) {
                throw ValidationException::withMessages(['credential' => 'Google sign-in could not be verified.']);
            }
            if ((int) ($info['exp'] ?? 0) < time()) {
                throw ValidationException::withMessages(['credential' => 'The Google sign-in has expired. Try again.']);
            }
        } else {
            $check = Http::timeout(15)->get('https://oauth2.googleapis.com/tokeninfo', ['access_token' => $data['access_token']])->json() ?? [];
            if (($check['aud'] ?? $check['azp'] ?? null) !== $clientId) {
                throw ValidationException::withMessages(['access_token' => 'Google sign-in could not be verified.']);
            }
            $info = Http::timeout(15)->withToken($data['access_token'])->get('https://www.googleapis.com/oauth2/v3/userinfo')->json() ?? [];
        }
        $verified = filter_var($info['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (empty($info['sub']) || empty($info['email']) || ! $verified) {
            throw ValidationException::withMessages(['credential' => 'Your Google account has no verified email address.']);
        }

        return $this->signIn($request, 'google_id', (string) $info['sub'], (string) $info['email'], $info['name'] ?? null, $info['picture'] ?? null, $data);
    }

    public function facebook(Request $request): JsonResponse
    {
        $data = $request->validate([
            'access_token' => 'required|string',
            'business_name' => 'nullable|string|max:255',
            'business_id' => 'nullable|uuid',
        ]);
        $appId = (string) (config('services.facebook.app_id') ?: config('services.meta.app_id'));
        $secret = (string) (config('services.facebook.app_secret') ?: config('services.meta.app_secret'));
        if ($appId === '' || $secret === '') {
            throw new ServiceUnavailableException('Facebook sign-in is not configured (META_APP_ID / META_APP_SECRET).');
        }
        $graph = rtrim((string) config('services.meta.graph_url'), '/').'/'.config('services.meta.graph_version');
        $debug = Http::timeout(15)->get($graph.'/debug_token', ['input_token' => $data['access_token'], 'access_token' => $appId.'|'.$secret])->json('data') ?? [];
        if (empty($debug['is_valid']) || (string) ($debug['app_id'] ?? '') !== $appId) {
            throw ValidationException::withMessages(['access_token' => 'Facebook sign-in could not be verified.']);
        }
        $me = Http::timeout(15)->get($graph.'/me', [
            'fields' => 'id,name,email,picture.type(large)',
            'access_token' => $data['access_token'],
            'appsecret_proof' => hash_hmac('sha256', $data['access_token'], $secret),
        ])->json() ?? [];
        if (empty($me['id']) || empty($me['email'])) {
            throw ValidationException::withMessages(['access_token' => 'Allow access to your email address to sign in with Facebook.']);
        }

        return $this->signIn($request, 'facebook_id', (string) $me['id'], (string) $me['email'], $me['name'] ?? null, $me['picture']['data']['url'] ?? null, $data);
    }

    public function apple(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_token' => 'required_without:ticket|nullable|string',
            'ticket' => 'nullable|string',
            'name' => 'nullable|string|max:255',
            'business_name' => 'nullable|string|max:255',
            'business_id' => 'nullable|uuid',
        ]);
        if (! empty($data['ticket'])) {
            $ticket = $this->readTicket($data['ticket']);
            $claims = $ticket['claims'];
            $data['name'] = $data['name'] ?? $ticket['name'] ?? null;
        } else {
            $claims = $this->verifyAppleToken($data['id_token']);
        }

        return $this->signIn($request, 'apple_id', (string) $claims['sub'], (string) $claims['email'], $data['name'] ?? null, null, $data);
    }

    /** Apple "form_post" redirect: verifies the token and hands the front end a short-lived one-time ticket. */
    public function appleCallback(Request $request): RedirectResponse
    {
        $front = rtrim((string) config('services.frontend_url'), '/');
        try {
            $idToken = (string) $request->input('id_token');
            if ($request->filled('error') || $idToken === '') {
                throw new \RuntimeException((string) ($request->input('error') ?: 'missing_token'));
            }
            $claims = $this->verifyAppleToken($idToken);
            $user = json_decode((string) $request->input('user', ''), true);
            $name = trim(($user['name']['firstName'] ?? '').' '.($user['name']['lastName'] ?? '')) ?: null;
            $id = Str::random(40);
            Cache::put('apple_ticket:'.$id, ['claims' => $claims, 'name' => $name], now()->addMinutes(5));

            return redirect()->away($front.'/signin?apple_ticket='.Crypt::encryptString($id));
        } catch (\Throwable $e) {
            return redirect()->away($front.'/signin?error='.urlencode('apple_signin_failed'));
        }
    }

    private function verifyAppleToken(string $idToken): array
    {
        $clientId = (string) config('services.apple.client_id');
        if ($clientId === '') {
            throw new ServiceUnavailableException('Apple sign-in is not configured (APPLE_CLIENT_ID).');
        }
        $jwks = Cache::remember('apple_jwks', 3600, fn () => Http::timeout(15)->get('https://appleid.apple.com/auth/keys')->json() ?? []);
        try {
            $claims = Jwt::verifyRs256($idToken, $jwks);
        } catch (\Throwable) {
            Cache::forget('apple_jwks');
            throw ValidationException::withMessages(['id_token' => 'Apple sign-in could not be verified.']);
        }
        $audiences = array_filter(array_map('trim', explode(',', $clientId)));
        if (($claims['iss'] ?? null) !== 'https://appleid.apple.com' || ! in_array($claims['aud'] ?? null, $audiences, true) || (int) ($claims['exp'] ?? 0) < time()) {
            throw ValidationException::withMessages(['id_token' => 'Apple sign-in could not be verified.']);
        }
        if (empty($claims['sub']) || empty($claims['email'])) {
            throw ValidationException::withMessages(['id_token' => 'Apple did not share an email address for this account.']);
        }

        return $claims;
    }

    private function readTicket(string $ticket): array
    {
        try {
            $id = Crypt::decryptString($ticket);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['ticket' => 'Invalid sign-in ticket.']);
        }
        $data = Cache::pull('apple_ticket:'.$id);
        if (! $data) {
            throw ValidationException::withMessages(['ticket' => 'The sign-in ticket expired. Try again.']);
        }

        return $data;
    }

    private function signIn(Request $request, string $column, string $providerId, string $email, ?string $name, ?string $avatar, array $data): JsonResponse
    {
        $email = strtolower(trim($email));
        $isNew = false;
        $user = User::where($column, $providerId)->first() ?? User::where('email', $email)->first();

        if (! $user) {
            $isNew = true;
            $displayName = trim((string) $name) ?: Str::before($email, '@');
            [$user] = $this->auth->register([
                'name' => $displayName,
                'email' => $email,
                'password' => Str::password(32),
                'business_name' => $data['business_name'] ?? $displayName."'s Business",
                'is_email_verified' => true,
            ]);
        }
        DB::table('users')->where('id', $user->id)->update(array_filter([
            $column => $providerId,
            'avatar_url' => $user->avatar_url ?: $avatar,
            'is_email_verified' => true,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ], fn ($v) => $v !== null));
        $user->refresh();

        if (! $user->is_active) {
            return ApiResponse::error('Your account is disabled.', 403);
        }

        $accounts = $this->auth->accounts($user);
        $ids = array_column($accounts, 'business_id');
        $want = $data['business_id'] ?? null;
        $businessId = in_array($want, $ids, true) ? $want
            : (in_array($user->current_business_id, $ids, true) ? $user->current_business_id : ($ids[0] ?? null));
        $business = $businessId ? Business::find($businessId) : null;

        if ($business?->two_factor_enabled) {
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

        return ApiResponse::success($this->auth->issueToken($user, $businessId, $request) + [
            'requires_2fa' => false,
            'requires_account_selection' => $want === null && count($accounts) > 1,
            'accounts' => $accounts,
            'is_new_user' => $isNew,
        ], $isNew ? 'Account created' : 'Signed in');
    }
}
