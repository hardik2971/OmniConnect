<?php

namespace App\Services\Connectors;

use Illuminate\Support\Facades\Crypt;

/** Signed + encrypted, short-lived OAuth `state` carrying the business id through an unauthenticated callback. */
final class OAuthState
{
    public static function make(string $businessId, string $purpose, int $ttlSeconds = 600): string
    {
        return Crypt::encryptString(json_encode(['b' => $businessId, 'p' => $purpose, 'exp' => time() + $ttlSeconds]));
    }

    /** Returns the business id, or null when the state is forged, for another purpose, or expired. */
    public static function verify(string $state, string $purpose): ?string
    {
        try {
            $data = json_decode(Crypt::decryptString($state), true);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($data) || ($data['p'] ?? null) !== $purpose || ($data['exp'] ?? 0) < time() || empty($data['b'])) {
            return null;
        }

        return (string) $data['b'];
    }
}
