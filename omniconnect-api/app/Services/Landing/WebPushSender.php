<?php

namespace App\Services\Landing;

use Illuminate\Support\Facades\Http;

/**
 * Minimal Web Push sender: RFC 8291 (aes128gcm payload encryption) + RFC 8292 (VAPID, ES256).
 * Keys (base64url, as produced by the `web-push` tooling): services.webpush.{public_key,private_key,subject}.
 */
class WebPushSender
{
    public function isConfigured(): bool
    {
        return (bool) config('services.webpush.public_key') && (bool) config('services.webpush.private_key');
    }

    /**
     * @return array{ok: bool, expired: bool, status: int}
     */
    public function send(string $endpoint, string $p256dh, string $auth, array $payload, int $ttl = 86400): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'expired' => false, 'status' => 0];
        }
        $body = $this->encrypt(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), self::b64d($p256dh), self::b64d($auth));
        $vapid = $this->vapidHeader($endpoint);

        $response = Http::withHeaders([
            'Authorization' => $vapid,
            'Content-Encoding' => 'aes128gcm',
            'TTL' => (string) $ttl,
            'Urgency' => 'normal',
        ])->timeout(15)->connectTimeout(10)->withBody($body, 'application/octet-stream')->post($endpoint);

        $status = $response->status();

        return ['ok' => $response->successful(), 'expired' => in_array($status, [404, 410], true), 'status' => $status];
    }

    // ── Encryption (RFC 8291) ────────────────────────────────────────────────

    public function encrypt(string $plaintext, string $uaPublic, string $authSecret): string
    {
        $local = self::newEcKey();
        $details = openssl_pkey_get_details($local);
        $asPublic = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $peer = openssl_pkey_get_public(self::publicKeyPem($uaPublic));
        $sharedSecret = openssl_pkey_derive($peer, $local, 32);
        if ($sharedSecret === false) {
            throw new \RuntimeException('Invalid push subscription key.');
        }

        $ikm = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $tag = '';
        $cipher = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }

    // ── VAPID (RFC 8292) ─────────────────────────────────────────────────────

    public function vapidHeader(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        $aud = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
        $header = self::b64e(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64e(json_encode([
            'aud' => $aud,
            'exp' => time() + 12 * 3600,
            'sub' => config('services.webpush.subject') ?: 'mailto:support@example.com',
        ], JSON_UNESCAPED_SLASHES));
        $input = $header.'.'.$claims;

        $publicRaw = self::b64d((string) config('services.webpush.public_key'));
        $privateRaw = self::b64d((string) config('services.webpush.private_key'));
        $key = openssl_pkey_get_private(self::privateKeyPem($privateRaw, $publicRaw));
        openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256);
        $jwt = $input.'.'.self::b64e(self::derToRaw($der));

        return 'vapid t='.$jwt.', k='.self::b64e($publicRaw);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Fresh P-256 key. Falls back to PHP's bundled openssl.cnf when no OPENSSL_CONF is set (Windows builds). */
    public static function newEcKey(): \OpenSSLAsymmetricKey
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = openssl_pkey_new($options);
        if ($key === false) {
            $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
            $key = is_file($bundled) ? openssl_pkey_new($options + ['config' => $bundled]) : false;
        }
        if ($key === false) {
            throw new \RuntimeException('OpenSSL could not generate an EC key (check OPENSSL_CONF).');
        }

        return $key;
    }

    public static function b64e(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64d(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
    }

    private static function publicKeyPem(string $uncompressed): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$uncompressed;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function privateKeyPem(string $d, string $publicUncompressed): string
    {
        $der = hex2bin('30770201010420').str_pad($d, 32, "\0", STR_PAD_LEFT)
            .hex2bin('a00a06082a8648ce3d030107a144034200').$publicUncompressed;

        return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
    }

    /** ASN.1 DER ECDSA signature → 64-byte r||s. */
    private static function derToRaw(string $der): string
    {
        $offset = 3; // 0x30 len 0x02
        $rLen = ord($der[$offset]);
        $r = substr($der, $offset + 1, $rLen);
        $offset += 1 + $rLen + 1;
        $sLen = ord($der[$offset]);
        $s = substr($der, $offset + 1, $sLen);

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }
}
