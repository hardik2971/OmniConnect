<?php

namespace App\Services\Notifications;

use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Support\Jwt;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Push fan-out to every transport (port of web-push.service sendPushToWabaUsers / sendToSubscription):
 *  - webpush: RFC 8030/8291/8292 — VAPID-signed, aes128gcm-encrypted payloads to browsers;
 *  - fcm:     Android via FcmService (FCM HTTP v1);
 *  - apns:    iOS via ApnsService (token-based, HTTP/2).
 * Each transport is skipped with a debug log when unconfigured; any one configured is enough to fan out.
 * Permanently dead credentials (Web Push 404/410, FCM UNREGISTERED/SENDER_ID_MISMATCH/bad token,
 * APNs 410/Unregistered) deactivate the subscription; anything else is logged and never breaks the caller.
 */
class PushService
{
    public function __construct(private FcmService $fcm, private ApnsService $apns) {}

    /** Web Push (VAPID) is configured. */
    public function isConfigured(): bool
    {
        return (bool) (config('services.vapid.public_key') && config('services.vapid.private_key'));
    }

    /** @return array{webpush: bool, fcm: bool, apns: bool} which transports can deliver right now */
    public function transports(): array
    {
        return ['webpush' => $this->isConfigured(), 'fcm' => $this->fcm->isConfigured(), 'apns' => $this->apns->isConfigured()];
    }

    /**
     * Fan-out to browsers, Android and iOS, honouring preferences (allow_desktop, {event}_desktop,
     * sound flags — the `_desktop` columns mean "notify me" on phones too).
     *
     * @param  array|null  $userIds  null = every member with an active subscription
     */
    public function sendToUsers(string $businessId, ?array $userIds, array $message): int
    {
        if ($userIds === []) {
            return 0;
        }
        $transports = array_keys(array_filter($this->transports()));
        if (! $transports) {
            Log::debug('Push skipped: no transport configured (VAPID / FCM / APNs).');

            return 0;
        }

        return Tenant::run($businessId, function () use ($businessId, $userIds, $message, $transports) {
            $subs = PushSubscription::where('is_active', true)->whereIn('provider', $transports)
                ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))->get();
            if ($subs->isEmpty()) {
                return 0;
            }
            $prefs = NotificationPreference::whereIn('user_id', $subs->pluck('user_id')->unique())->get()->keyBy('user_id');
            $event = $message['event'] ?? (($message['type'] ?? null) === 'conversation' ? 'msg_received' : null);
            $badges = $this->badges($subs->where('provider', 'apns')->pluck('user_id')->unique()->values()->all());

            $sent = 0;
            foreach ($subs as $sub) {
                $pref = $prefs->get($sub->user_id);
                if ($pref && ! $pref->allow_desktop) {
                    continue;
                }
                if ($pref && $event && isset($pref->{$event.'_desktop'}) && ! $pref->{$event.'_desktop'}) {
                    continue;
                }
                // A notification type the member muted reaches neither the bell nor their devices.
                if ($pref && ! empty($message['type']) && in_array($message['type'], (array) $pref->muted_types, true)) {
                    continue;
                }
                $silent = $pref ? ! ($pref->allow_sound && (! $event || ($pref->{$event.'_sound'} ?? true))) : false;
                $result = $this->deliver($sub, $this->payload($businessId, $message, $silent), [
                    'silent' => $silent,
                    'badge' => $badges[$sub->user_id] ?? null,
                ]);
                $sent += $result === true ? 1 : 0;
            }

            return $sent;
        });
    }

    /**
     * Send one payload to one subscription over the transport its `provider` names.
     * A row missing its credentials is skipped (not deactivated): malformed ≠ device gone.
     *
     * @param  array  $options  ['silent' => bool, 'badge' => ?int] for native transports
     * @return true|string true on success, otherwise an error string
     */
    public function deliver(PushSubscription $sub, array $payload, array $options = []): bool|string
    {
        if (in_array($sub->provider, ['fcm', 'apns'], true)) {
            return $this->deliverNative($sub, $payload, $options);
        }

        if (! $this->isConfigured()) {
            Log::debug('Web push skipped: VAPID keys not configured.');

            return 'Web push is not configured.';
        }
        if (! $sub->endpoint || ! $sub->p256dh || ! $sub->auth) {
            return 'Subscription has no Web Push keys.';
        }

        try {
            $body = $this->encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sub->p256dh, $sub->auth);
            $origin = parse_url($sub->endpoint, PHP_URL_SCHEME).'://'.parse_url($sub->endpoint, PHP_URL_HOST);
            $jwt = Jwt::signEs256([
                'aud' => $origin,
                'exp' => time() + 12 * 3600,
                'sub' => config('services.vapid.subject') ?: 'mailto:support@omniconnect.local',
            ], $this->vapidPrivatePem());

            $response = Http::withHeaders([
                'TTL' => '86400',
                'Urgency' => 'high',
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'Authorization' => 'vapid t='.$jwt.', k='.config('services.vapid.public_key'),
            ])->timeout(15)->withBody($body, 'application/octet-stream')->post($sub->endpoint);
        } catch (\Throwable $e) {
            Log::warning('Web push failed', ['subscription' => $sub->id, 'error' => $e->getMessage()]);

            return $e->getMessage();
        }

        if (in_array($response->status(), [404, 410], true)) {
            $sub->update(['is_active' => false]);

            return 'Subscription expired.';
        }
        if ($response->failed()) {
            return 'Push service responded with HTTP '.$response->status();
        }
        $sub->update(['last_used_at' => now()]);

        return true;
    }

    /** FCM (Android) / APNs (iOS) delivery; an expired token deactivates the row like the reference. */
    private function deliverNative(PushSubscription $sub, array $payload, array $options): bool|string
    {
        $transport = $sub->provider === 'fcm' ? $this->fcm : $this->apns;
        if (! $transport->isConfigured()) {
            Log::debug('Push skipped: '.strtoupper($sub->provider).' not configured.', ['subscription' => $sub->id]);

            return strtoupper($sub->provider).' is not configured.';
        }
        if (! $sub->token) {
            Log::warning('Push subscription has no token', ['subscription' => $sub->id, 'provider' => $sub->provider]);

            return 'Subscription has no device token.';
        }

        try {
            $result = $transport->send($sub->token, $payload, $options);
        } catch (\Throwable $e) { // the transports never throw, but a failure must never cost the caller
            Log::warning('Push send failed', ['subscription' => $sub->id, 'provider' => $sub->provider, 'error' => $e->getMessage()]);

            return $e->getMessage();
        }

        if ($result['expired']) {
            $sub->update(['is_active' => false]);

            return 'Subscription expired.';
        }
        if ($result['error'] !== null) {
            return (string) $result['error'];
        }
        $sub->update(['last_used_at' => now()]);

        return true;
    }

    /**
     * iOS app-icon badge = each recipient's own unread count (their own + business-wide notifications).
     * Degrades to no badge on failure: a push with a stale badge beats no push at all.
     *
     * @return array<string, int>
     */
    private function badges(array $userIds): array
    {
        $badges = [];
        foreach ($userIds as $userId) {
            try {
                $badges[$userId] = Notification::query()->whereNull('read_at')
                    ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $userId))->count();
            } catch (\Throwable $e) {
                Log::warning('Unread count for push badge failed', ['error' => $e->getMessage()]);
            }
        }

        return $badges;
    }

    public function payload(string $businessId, array $m, bool $silent = false): array
    {
        $body = trim((string) ($m['body'] ?? ''));
        $payload = [
            'title' => $m['title'] ?? config('app.name'),
            'body' => $body !== '' ? mb_substr($body, 0, 120) : 'New message received',
            'description' => $body,
            'type' => $m['type'] ?? 'system',
            'url' => $m['url'] ?? '/notifications',
            'business_id' => $businessId,
            'notification_id' => $m['notification_id'] ?? null,
            'conversation_id' => $m['conversation_id'] ?? null,
            'message_id' => $m['message_id'] ?? null,
            'call_id' => $m['call_id'] ?? null,
            'actions' => [['action' => 'open', 'title' => 'View'], ['action' => 'mark_read', 'title' => 'Mark as read']],
        ];
        if (! empty($m['notification_id'])) {
            $payload['action_token'] = $this->actionToken($m['notification_id'], $businessId);
            $payload['push_action_url'] = url('/api/v1/push/actions/mark-read');
        }
        if ($silent) {
            $payload['silent'] = true;
        }

        return $payload;
    }

    /** Signed, 10-minute token letting the service worker mark a notification read without a session. */
    public function actionToken(string $notificationId, string $businessId): string
    {
        $body = Jwt::b64urlEncode(json_encode([
            'notification_id' => $notificationId, 'business_id' => $businessId, 'action' => 'mark_read', 'exp' => time() + 600,
        ]));

        return $body.'.'.Jwt::b64urlEncode(hash_hmac('sha256', $body, $this->actionSecret(), true));
    }

    /** @return array{notification_id: string, business_id: string}|null */
    public function verifyActionToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        $expected = Jwt::b64urlEncode(hash_hmac('sha256', $parts[0], $this->actionSecret(), true));
        if (! hash_equals($expected, $parts[1])) {
            return null;
        }
        $data = json_decode(Jwt::b64urlDecode($parts[0]), true);
        if (! is_array($data) || ($data['action'] ?? null) !== 'mark_read' || ! is_int($data['exp'] ?? null) || $data['exp'] < time()
            || empty($data['notification_id']) || empty($data['business_id'])) {
            return null;
        }

        return $data;
    }

    private function actionSecret(): string
    {
        return (string) (config('services.vapid.action_secret') ?: config('app.key'));
    }

    private function vapidPrivatePem(): string
    {
        $public = Jwt::b64urlDecode((string) config('services.vapid.public_key'));
        $private = Jwt::b64urlDecode((string) config('services.vapid.private_key'));

        return Jwt::ecRawPrivateKeyToPem($private, $public);
    }

    /** RFC 8291 aes128gcm content encoding. */
    private function encrypt(string $plaintext, string $userPublicB64, string $authB64): string
    {
        $userPublic = Jwt::b64urlDecode($userPublicB64);
        $authSecret = Jwt::b64urlDecode($authB64);

        $local = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $details = openssl_pkey_get_details($local);
        $localPublic = "\x04".str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $shared = openssl_pkey_derive(openssl_pkey_get_public(Jwt::ecRawPublicKeyToPem($userPublic)), $local, 32);
        if ($shared === false) {
            throw new \RuntimeException('Could not derive the Web Push shared secret.');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00".$userPublic.$localPublic, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $cipher = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt.pack('N', 4096).chr(strlen($localPublic)).$localPublic.$cipher.$tag;
    }
}
