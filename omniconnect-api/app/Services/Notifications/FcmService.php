<?php

namespace App\Services\Notifications;

use App\Support\Jwt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Android push over the FCM HTTP v1 API (port of fcm.service.ts).
 *
 * Plain REST behind an OAuth2 access token minted from a service account (RS256 JWT-bearer grant,
 * signed with openssl_sign) — no firebase-admin / google-auth library. The access token is cached
 * until a minute before it expires.
 *
 * Contract shared with ApnsService: send() never throws; it returns ['expired' => true] only when the
 * token is permanently dead so the caller can deactivate the subscription.
 */
class FcmService
{
    public const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public const SEND_URL = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';

    private ?array $account = null;

    public function isConfigured(): bool
    {
        $a = $this->account();

        return $a['project_id'] !== '' && $a['client_email'] !== '' && $a['private_key'] !== '';
    }

    /**
     * @param  array  $payload  PushService::payload() shape (title, body, url, type, *_id…)
     * @param  array  $options  ['silent' => bool]
     * @return array{expired: bool, status: ?int, error: ?string}
     */
    public function send(string $token, array $payload, array $options = []): array
    {
        if (! $this->isConfigured()) {
            Log::debug('FCM push skipped: not configured (FCM_CREDENTIALS or FCM_PROJECT_ID/CLIENT_EMAIL/PRIVATE_KEY).');

            return ['expired' => false, 'status' => null, 'error' => 'FCM is not configured.'];
        }

        try {
            $response = Http::withToken($this->accessToken())->acceptJson()->timeout(10)
                ->post(sprintf(self::SEND_URL, rawurlencode($this->account()['project_id'])), $this->message($token, $payload, $options));
        } catch (\Throwable $e) {
            Log::warning('FCM send failed', ['error' => $e->getMessage()]);

            return ['expired' => false, 'status' => null, 'error' => $e->getMessage()];
        }

        if ($response->successful()) {
            return ['expired' => false, 'status' => $response->status(), 'error' => null];
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey()); // stale/revoked access token: mint a fresh one next time
        }

        $error = (array) $response->json('error', []);
        $errorCode = collect($error['details'] ?? [])->pluck('errorCode')->filter()->first() ?? ($error['status'] ?? '');
        $message = (string) ($error['message'] ?? $response->body());

        // UNREGISTERED (uninstalled / rotated), SENDER_ID_MISMATCH (other Firebase project), and
        // INVALID_ARGUMENT only when it complains about the registration token itself — a bad
        // payload of ours is also INVALID_ARGUMENT and must never wipe every device.
        $dead = $errorCode === 'UNREGISTERED'
            || $errorCode === 'SENDER_ID_MISMATCH'
            || ($errorCode === 'INVALID_ARGUMENT' && preg_match('/registration token/i', $message));
        if ($dead) {
            return ['expired' => true, 'status' => $response->status(), 'error' => $errorCode];
        }

        Log::warning('FCM send failed', ['status' => $response->status(), 'error_code' => $errorCode, 'message' => $message]);

        return ['expired' => false, 'status' => $response->status(), 'error' => $errorCode ?: 'HTTP '.$response->status()];
    }

    /** The v1 message. A ringing call is data-only so the app can draw Accept/Decline itself. */
    public function message(string $token, array $payload, array $options = []): array
    {
        $isCall = ! empty($payload['call_id']);
        $data = $this->dataStrings($payload);
        if ($isCall) {
            $data['title'] = (string) ($payload['title'] ?? '');
            $data['body'] = (string) ($payload['body'] ?? '');
        }

        // Deliberately no `tag` / `collapse_key`: both discard earlier messages instead of grouping.
        $message = ['token' => $token];
        if (! $isCall) {
            $message['notification'] = ['title' => (string) ($payload['title'] ?? ''), 'body' => (string) ($payload['body'] ?? '')];
        }
        $message['android'] = ['priority' => 'HIGH'];
        if (! $isCall) {
            // Channel ids must match the app's PushChannels (a sound is fixed per channel).
            $message['android']['notification'] = [
                'channel_id' => ! empty($options['silent']) ? 'push_silent' : 'push_default',
                'notification_priority' => 'PRIORITY_HIGH',
            ];
        }
        $message['data'] = (object) $data;

        return ['message' => $message];
    }

    /** OAuth2 access token via the JWT-bearer grant (RFC 7523), cached until shortly before expiry. */
    public function accessToken(): string
    {
        $cached = Cache::get($this->cacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $a = $this->account();
        $now = time();
        $assertion = self::signRs256([
            'iss' => $a['client_email'],
            'scope' => self::SCOPE,
            'aud' => $a['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ], $a['private_key']);

        $response = Http::asForm()->acceptJson()->timeout(10)->post($a['token_uri'], [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);
        $token = (string) $response->json('access_token', '');
        if (! $response->successful() || $token === '') {
            throw new \RuntimeException('FCM OAuth token request failed: HTTP '.$response->status().' '.$response->json('error', ''));
        }
        $ttl = max(60, (int) $response->json('expires_in', 3600) - 60);
        Cache::put($this->cacheKey(), $token, $ttl);

        return $token;
    }

    /** RS256 JWT signed with a PEM RSA private key (service-account key). */
    public static function signRs256(array $payload, string $privateKeyPem): string
    {
        $input = Jwt::b64urlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.Jwt::b64urlEncode(json_encode($payload));
        $key = openssl_pkey_get_private($privateKeyPem);
        if (! $key || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the FCM assertion with the configured service-account key.');
        }

        return $input.'.'.Jwt::b64urlEncode($signature);
    }

    /** Resolved service account: individual env fields win over the JSON (path or inline). */
    public function account(): array
    {
        if ($this->account !== null) {
            return $this->account;
        }
        $json = [];
        $raw = trim((string) config('services.fcm.credentials'));
        if ($raw !== '') {
            if (! str_starts_with($raw, '{') && is_file($raw)) {
                $raw = (string) file_get_contents($raw);
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $json = $decoded;
            } else {
                Log::warning('FCM_CREDENTIALS is neither a readable file nor valid JSON.');
            }
        }

        return $this->account = [
            'project_id' => (string) (config('services.fcm.project_id') ?: ($json['project_id'] ?? '')),
            'client_email' => (string) (config('services.fcm.client_email') ?: ($json['client_email'] ?? '')),
            // Stored single-line in .env: restore the real newlines the PEM parser needs.
            'private_key' => str_replace('\\n', "\n", (string) (config('services.fcm.private_key') ?: ($json['private_key'] ?? ''))),
            'token_uri' => (string) ($json['token_uri'] ?? self::TOKEN_URI),
        ];
    }

    /** FCM rejects non-string data values; empty ones are dropped. */
    private function dataStrings(array $payload): array
    {
        $data = [];
        foreach (['url', 'type', 'business_id', 'notification_id', 'conversation_id', 'message_id', 'call_id'] as $key) {
            $v = $payload[$key] ?? null;
            if ($v !== null && $v !== '') {
                $data[$key] = (string) $v;
            }
        }

        return $data;
    }

    private function cacheKey(): string
    {
        return 'push:fcm:token:'.sha1($this->account()['client_email']);
    }
}
