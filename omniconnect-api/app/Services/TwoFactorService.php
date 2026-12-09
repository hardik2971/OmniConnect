<?php

namespace App\Services;

/** RFC 6238 TOTP (SHA1, 6 digits, 30s) with ±1 step drift, plus base32 secret generation. */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $length = 32): string
    {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    public const RECOVERY_CODE_COUNT = 10;

    /**
     * Issues a fresh set of single-use recovery codes for the business (replacing any old set).
     * Only SHA-256 hashes are stored; the plain codes are returned once, for the UI to show.
     *
     * @return string[] e.g. "k3f9q-x7m2p"
     */
    public function issueRecoveryCodes(\App\Models\Business $business): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5);
        }
        $business->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => $this->hashRecoveryCode($c), $codes)])->save();

        return $codes;
    }

    /** True when $code looks like a recovery code rather than a 6-digit OTP. */
    public function looksLikeRecoveryCode(?string $code): bool
    {
        return is_string($code) && preg_match('/^[a-z0-9]{5}-?[a-z0-9]{5}$/i', trim($code)) === 1 && ! ctype_digit(trim($code));
    }

    /** Consumes one recovery code (single use). */
    public function consumeRecoveryCode(\App\Models\Business $business, string $code): bool
    {
        $hashes = (array) ($business->two_factor_recovery_codes ?? []);
        $hash = $this->hashRecoveryCode($code);
        foreach ($hashes as $i => $stored) {
            if (is_string($stored) && hash_equals($stored, $hash)) {
                unset($hashes[$i]);
                $business->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public function remainingRecoveryCodes(\App\Models\Business $business): int
    {
        return count((array) ($business->two_factor_recovery_codes ?? []));
    }

    private function hashRecoveryCode(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^a-z0-9]/i', '', $code)));
    }

    public function otpauthUrl(string $secret, string $label, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$label).'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30';
    }

    public function verifyTotp(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6 || $secret === '') {
            return false;
        }
        $step = intdiv(time(), 30);
        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals($this->totpAt($secret, $step + $i), $code)) {
                return true;
            }
        }

        return false;
    }

    private function totpAt(string $secret, int $counter): string
    {
        $key = $this->base32Decode($secret);
        $hash = hash_hmac('sha1', pack('N*', 0, $counter), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(rtrim($secret, '='));
        $bits = '';
        foreach (str_split($secret) as $char) {
            $pos = strpos(self::ALPHABET, $char);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
