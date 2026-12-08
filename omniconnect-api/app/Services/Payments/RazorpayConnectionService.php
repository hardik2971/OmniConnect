<?php

namespace App\Services\Payments;

use App\Models\RazorpayConnection;

/**
 * A merchant's own Razorpay account. Every QR code, payment link and refund runs on the
 * client built here, so the money is collected straight into their account.
 * All methods take an explicit business id (works from webhooks/schedulers too).
 */
class RazorpayConnectionService
{
    public function find(string $businessId): ?RazorpayConnection
    {
        return RazorpayConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
    }

    public static function modeOf(string $keyId): ?string
    {
        return str_starts_with($keyId, 'rzp_live') ? 'Live' : (str_starts_with($keyId, 'rzp_test') ? 'Test' : null);
    }

    public static function maskKeyId(?string $keyId): ?string
    {
        return $keyId ? substr($keyId, 0, 12).'••••'.substr($keyId, -4) : null;
    }

    public function toStatus(?RazorpayConnection $conn): array
    {
        if (! $conn) {
            return [
                'connected' => false, 'mode' => null, 'key_id_masked' => null, 'has_webhook_secret' => false,
                'qr_codes_enabled' => null, 'connected_at' => null, 'last_checked_at' => null,
                'last_webhook_at' => null, 'last_webhook_error' => null,
            ];
        }

        return [
            'connected' => true,
            'mode' => $conn->mode,
            'key_id_masked' => self::maskKeyId($this->decrypted($conn, 'key_id_encrypted')),
            'has_webhook_secret' => (bool) $conn->getRawOriginal('webhook_secret_encrypted'),
            'qr_codes_enabled' => $conn->qr_codes_enabled,
            'connected_at' => $conn->created_at?->toIso8601String(),
            'last_checked_at' => $conn->last_checked_at?->toIso8601String(),
            'last_webhook_at' => $conn->last_webhook_at?->toIso8601String(),
            'last_webhook_error' => $conn->last_webhook_error,
        ];
    }

    /** Read an encrypted attribute, null when it cannot be decrypted (rotated APP_KEY). */
    private function decrypted(RazorpayConnection $conn, string $attribute): ?string
    {
        try {
            $value = $conn->{$attribute};

            return is_string($value) && $value !== '' ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Check a key pair: authentication is pass/fail; QR Codes is reported separately because
     * Razorpay enables that product per account.
     *
     * @return array{ok: bool, qr_codes_enabled: ?bool, error: ?string}
     */
    public function probe(string $keyId, string $keySecret): array
    {
        $client = new RazorpayClient($keyId, $keySecret);
        try {
            $client->listPayments(1);
        } catch (RazorpayApiException $e) {
            return ['ok' => false, 'qr_codes_enabled' => null, 'error' => $e->getMessage() ?: 'Razorpay rejected these API keys.'];
        }
        try {
            $client->listQrCodes(1);
            $qr = true;
        } catch (RazorpayApiException) {
            $qr = false;
        }

        return ['ok' => true, 'qr_codes_enabled' => $qr, 'error' => null];
    }

    /**
     * Save (or replace) the business's credentials after probing them. $onAccountChanged runs
     * while the PREVIOUS keys are still stored, so the old account's live requests can be closed.
     *
     * @return array{ok: bool, status?: array, error?: string}
     */
    public function connect(string $businessId, array $input, ?callable $onAccountChanged = null): array
    {
        $keyId = trim((string) $input['key_id']);
        $keySecret = trim((string) $input['key_secret']);
        $webhookSecret = trim((string) $input['webhook_secret']);

        $probe = $this->probe($keyId, $keySecret);
        if (! $probe['ok']) {
            return ['ok' => false, 'error' => $probe['error'] ?? 'Razorpay rejected these API keys.'];
        }

        $existing = $this->find($businessId);
        $existingKeyId = $existing ? $this->decrypted($existing, 'key_id_encrypted') : null;
        if ($existingKeyId && $existingKeyId !== $keyId && $onAccountChanged) {
            $onAccountChanged($businessId);
        }

        $conn = $existing ?? new RazorpayConnection;
        $conn->business_id = $businessId;
        $conn->fill([
            'mode' => self::modeOf($keyId),
            'key_id_encrypted' => $keyId,
            'key_secret_encrypted' => $keySecret,
            'webhook_secret_encrypted' => $webhookSecret,
            'qr_codes_enabled' => $probe['qr_codes_enabled'],
            'last_checked_at' => now(),
        ])->save();

        return ['ok' => true, 'status' => $this->toStatus($conn->fresh())];
    }

    /** Re-probe the stored keys (rotated key / newly enabled QR Codes). */
    public function recheck(string $businessId): array
    {
        $conn = $this->find($businessId);
        if (! $conn) {
            return ['ok' => false, 'error' => 'No Razorpay account is connected.'];
        }
        $keyId = $this->decrypted($conn, 'key_id_encrypted');
        $keySecret = $this->decrypted($conn, 'key_secret_encrypted');
        if (! $keyId || ! $keySecret) {
            return ['ok' => false, 'error' => 'The stored Razorpay credentials could not be read.'];
        }
        $probe = $this->probe($keyId, $keySecret);
        $conn->last_checked_at = now();
        if ($probe['ok']) {
            $conn->qr_codes_enabled = $probe['qr_codes_enabled'];
        }
        $conn->save();
        if (! $probe['ok']) {
            return ['ok' => false, 'error' => $probe['error'] ?? 'Razorpay rejected the stored API keys.'];
        }

        return ['ok' => true, 'status' => $this->toStatus($conn)];
    }

    public function status(string $businessId): array
    {
        return $this->toStatus($this->find($businessId));
    }

    public function disconnect(string $businessId): void
    {
        $this->find($businessId)?->delete();
    }

    /** A client on the business's own keys, or null when they have not connected. */
    public function clientFor(string $businessId): ?RazorpayClient
    {
        $conn = $this->find($businessId);
        if (! $conn) {
            return null;
        }
        $keyId = $this->decrypted($conn, 'key_id_encrypted');
        $keySecret = $this->decrypted($conn, 'key_secret_encrypted');

        return $keyId && $keySecret ? new RazorpayClient($keyId, $keySecret) : null;
    }

    public function isQrCodesEnabled(string $businessId): bool
    {
        return $this->find($businessId)?->qr_codes_enabled !== false;
    }

    /** Verify X-Razorpay-Signature (HMAC-SHA256 of the raw body) against the business's webhook secret. */
    public function verifyWebhook(string $businessId, string $rawBody, ?string $signature): bool
    {
        if (! $signature) {
            return false;
        }
        $conn = $this->find($businessId);
        $secret = $conn ? $this->decrypted($conn, 'webhook_secret_encrypted') : null;
        if (! $secret) {
            return false;
        }
        $matches = hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower(trim($signature)));
        // A mistyped secret otherwise fails silently forever — record the refusal.
        $conn->forceFill([
            'last_webhook_at' => now(),
            'last_webhook_error' => $matches ? null : 'A delivery failed signature verification.',
        ])->save();

        return $matches;
    }
}
