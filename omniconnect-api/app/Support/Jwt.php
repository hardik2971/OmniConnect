<?php

namespace App\Support;

/**
 * Minimal JWT/JOSE helpers used by social sign-in (Apple / Google id_token verification, Apple client secret)
 * and VAPID web push. RS256 verification from a JWK, ES256 signing from a PEM EC key.
 */
class Jwt
{
    public static function b64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }

        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }

    /** @return array{0: array, 1: array, 2: string, 3: string} header, payload, signing input, raw signature */
    public static function decode(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('Malformed token.');
        }
        $header = json_decode(self::b64urlDecode($parts[0]), true);
        $payload = json_decode(self::b64urlDecode($parts[1]), true);
        if (! is_array($header) || ! is_array($payload)) {
            throw new \InvalidArgumentException('Malformed token.');
        }

        return [$header, $payload, $parts[0].'.'.$parts[1], self::b64urlDecode($parts[2])];
    }

    /** Verifies an RS256 JWT against a JWKS key list; returns the payload. */
    public static function verifyRs256(string $jwt, array $jwks): array
    {
        [$header, $payload, $input, $signature] = self::decode($jwt);
        if (($header['alg'] ?? '') !== 'RS256') {
            throw new \InvalidArgumentException('Unsupported token algorithm.');
        }
        $jwk = collect($jwks)->firstWhere('kid', $header['kid'] ?? null);
        if (! $jwk) {
            throw new \InvalidArgumentException('Token was signed with an unknown key.');
        }
        $pem = self::rsaJwkToPem($jwk['n'], $jwk['e']);
        if (openssl_verify($input, $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new \InvalidArgumentException('Token signature is invalid.');
        }
        if (isset($payload['exp']) && $payload['exp'] < time() - 60) {
            throw new \InvalidArgumentException('Token has expired.');
        }

        return $payload;
    }

    /** ES256 JWT signed with a PEM (PKCS#8 / SEC1) EC P-256 private key. */
    public static function signEs256(array $payload, string $privateKeyPem, array $header = []): string
    {
        $header = ['alg' => 'ES256', 'typ' => 'JWT'] + $header;
        $input = self::b64urlEncode(json_encode($header)).'.'.self::b64urlEncode(json_encode($payload));
        $key = openssl_pkey_get_private($privateKeyPem);
        if (! $key || ! openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign token with the configured key.');
        }

        return $input.'.'.self::b64urlEncode(self::derToRawSignature($der));
    }

    /** ECDSA DER signature → 64-byte r||s. */
    public static function derToRawSignature(string $der): string
    {
        $offset = 3; // 0x30 len 0x02
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }
        $rLen = ord($der[$offset]);
        $r = substr($der, $offset + 1, $rLen);
        $offset += 1 + $rLen + 1;
        $sLen = ord($der[$offset]);
        $s = substr($der, $offset + 1, $sLen);

        $fix = fn (string $v) => str_pad(ltrim($v, "\x00"), 32, "\x00", STR_PAD_LEFT);

        return $fix($r).$fix($s);
    }

    public static function rsaJwkToPem(string $n, string $e): string
    {
        $modulus = self::b64urlDecode($n);
        $exponent = self::b64urlDecode($e);
        $int = fn (string $bytes) => "\x02".self::derLength(strlen($bytes = (ord($bytes[0]) > 0x7F ? "\x00".$bytes : $bytes))).$bytes;
        $rsaPublicKey = "\x30".self::derLength(strlen($seq = $int($modulus).$int($exponent))).$seq;
        $algorithm = "\x30\x0D\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01\x05\x00";
        $bitString = "\x03".self::derLength(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $spki = "\x30".self::derLength(strlen($algorithm.$bitString)).$algorithm.$bitString;

        return self::pem('PUBLIC KEY', $spki);
    }

    /** Raw uncompressed P-256 public key (65 bytes) → PEM. */
    public static function ecRawPublicKeyToPem(string $raw): string
    {
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');

        return self::pem('PUBLIC KEY', $prefix.$raw);
    }

    /** Raw P-256 private scalar (32 bytes) + raw public key (65 bytes) → SEC1 PEM. */
    public static function ecRawPrivateKeyToPem(string $d, string $publicRaw): string
    {
        $der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$publicRaw;

        return self::pem('EC PRIVATE KEY', $der);
    }

    /** DER bytes → PEM text with the given label (e.g. "PUBLIC KEY"). */
    public static function pem(string $label, string $der): string
    {
        return "-----BEGIN {$label}-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END {$label}-----\n";
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
    }
}
