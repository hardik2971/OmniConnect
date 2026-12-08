<?php

namespace App\Services\Notifications;

use App\Support\Jwt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * iOS push over APNs with token-based auth (port of apns.service.ts).
 *
 * HTTP/2 POST to api.push.apple.com (or the sandbox) with an ES256 provider JWT signed by the .p8
 * key via openssl_sign. The provider token is cached for 50 minutes: Apple rejects tokens older than
 * 60 and answers TooManyProviderTokenUpdates when they are refreshed more than once per 20.
 *
 * Contract shared with FcmService: send() never throws; ['expired' => true] only for 410 /
 * Unregistered. BadDeviceToken is NOT treated as expired — it is almost always a sandbox/production
 * host mismatch, and deactivating on it would wipe every device the first time APNS_PRODUCTION is wrong.
 */
class ApnsService
{
    public const PRODUCTION_HOST = 'https://api.push.apple.com';

    public const SANDBOX_HOST = 'https://api.sandbox.push.apple.com';

    private const TOKEN_TTL_SECONDS = 50 * 60;

    private const MAX_THREAD_ID_BYTES = 64;

    public function isConfigured(): bool
    {
        return (bool) (config('services.apns.key_id') && config('services.apns.team_id')
            && config('services.apns.private_key') && config('services.apns.bundle_id'));
    }

    public function host(): string
    {
        return config('services.apns.production') ? self::PRODUCTION_HOST : self::SANDBOX_HOST;
    }

    /**
     * @param  array  $payload  PushService::payload() shape
     * @param  array  $options  ['silent' => bool, 'badge' => ?int]
     * @return array{expired: bool, status: ?int, error: ?string}
     */
    public function send(string $token, array $payload, array $options = []): array
    {
        if (! $this->isConfigured()) {
            Log::debug('APNs push skipped: not configured (APNS_KEY_ID / APNS_TEAM_ID / APNS_PRIVATE_KEY / APNS_BUNDLE_ID).');

            return ['expired' => false, 'status' => null, 'error' => 'APNs is not configured.'];
        }

        try {
            $response = Http::withOptions(['version' => 2.0])->timeout(10)->withHeaders([
                'authorization' => 'bearer '.$this->providerToken(),
                'apns-topic' => (string) config('services.apns.bundle_id'),
                'apns-push-type' => 'alert',
                'apns-priority' => '10',
                // Deliberately no apns-collapse-id: it REPLACES earlier notifications; grouping uses thread-id.
            ])->withBody(json_encode($this->body($payload, $options), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json')
                ->post($this->host().'/3/device/'.rawurlencode($token));
        } catch (\Throwable $e) {
            Log::warning('APNs send failed', ['error' => $e->getMessage()]);

            return ['expired' => false, 'status' => null, 'error' => $e->getMessage()];
        }

        $status = $response->status();
        if ($status === 200) {
            return ['expired' => false, 'status' => 200, 'error' => null];
        }
        $reason = (string) ($response->json('reason') ?? '');
        if ($status === 410 || $reason === 'Unregistered') {
            return ['expired' => true, 'status' => $status, 'error' => $reason ?: 'Unregistered'];
        }
        if ($reason === 'ExpiredProviderToken' || $reason === 'InvalidProviderToken') {
            Cache::forget($this->cacheKey());
        }

        Log::warning('APNs send failed', array_filter([
            'status' => $status,
            'reason' => $reason,
            'host' => $this->host(),
            'hint' => $reason === 'BadDeviceToken'
                ? 'BadDeviceToken usually means the token was issued for the other APNs environment — check APNS_PRODUCTION against the build being tested.'
                : null,
        ]));

        return ['expired' => false, 'status' => $status, 'error' => $reason ?: 'HTTP '.$status];
    }

    /** Custom keys are siblings of `aps` (Capacitor only surfaces top-level keys as notification.data). */
    public function body(array $payload, array $options = []): array
    {
        $aps = ['alert' => ['title' => (string) ($payload['title'] ?? ''), 'body' => (string) ($payload['body'] ?? '')]];
        if (empty($options['silent'])) {
            $aps['sound'] = 'default'; // omitted when the recipient has sound off → delivered silently
        }
        if (isset($options['badge']) && $options['badge'] !== null) {
            $aps['badge'] = (int) $options['badge']; // omitted when unknown: 0 would clear a real count
        }
        if (! empty($payload['conversation_id'])) {
            // thread-id GROUPS one conversation's messages without replacing any of them.
            $aps['thread-id'] = substr('conv_'.$payload['conversation_id'], 0, self::MAX_THREAD_ID_BYTES);
        }
        if (! empty($payload['call_id'])) {
            $aps['category'] = 'INCOMING_CALL';
        }

        $body = ['aps' => $aps];
        foreach (['url', 'type', 'business_id', 'notification_id', 'conversation_id', 'message_id', 'call_id'] as $key) {
            $v = $payload[$key] ?? null;
            if ($v !== null && $v !== '') {
                $body[$key] = (string) $v;
            }
        }

        return $body;
    }

    /** ES256 provider token {iss: team id, iat} with kid = key id, cached 50 minutes. */
    public function providerToken(): string
    {
        $cached = Cache::get($this->cacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $token = Jwt::signEs256(
            ['iss' => (string) config('services.apns.team_id'), 'iat' => time()],
            $this->privateKeyPem(),
            ['kid' => (string) config('services.apns.key_id')],
        );
        Cache::put($this->cacheKey(), $token, self::TOKEN_TTL_SECONDS);

        return $token;
    }

    /** The .p8 key: inline PEM (\n-escaped single line allowed) or a path to the file. */
    private function privateKeyPem(): string
    {
        $raw = trim((string) config('services.apns.private_key'));
        if (! str_contains($raw, '-----BEGIN') && is_file($raw)) {
            $raw = (string) file_get_contents($raw);
        }

        return str_replace('\\n', "\n", $raw);
    }

    private function cacheKey(): string
    {
        return 'push:apns:token:'.sha1(config('services.apns.team_id').'|'.config('services.apns.key_id'));
    }
}
