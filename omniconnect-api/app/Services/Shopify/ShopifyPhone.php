<?php

namespace App\Services\Shopify;

/**
 * Phone helpers for Shopify payloads (port of utils/shopify-phone-helper). Shopify stores
 * order/address phones as typed ("(437) 872-2294"), so each candidate is resolved against
 * the country of the address it came from.
 */
class ShopifyPhone
{
    /** ISO 3166-1 alpha-2 → international dialing code. */
    public const DIAL_CODES = [
        'US' => '1', 'CA' => '1', 'IN' => '91', 'GB' => '44', 'AU' => '61', 'NZ' => '64', 'IE' => '353',
        'AE' => '971', 'SA' => '966', 'QA' => '974', 'KW' => '965', 'OM' => '968', 'BH' => '973',
        'SG' => '65', 'MY' => '60', 'ID' => '62', 'PH' => '63', 'TH' => '66', 'VN' => '84', 'HK' => '852',
        'JP' => '81', 'CN' => '86', 'KR' => '82', 'PK' => '92', 'BD' => '880', 'LK' => '94', 'NP' => '977',
        'DE' => '49', 'FR' => '33', 'ES' => '34', 'IT' => '39', 'NL' => '31', 'BE' => '32', 'CH' => '41',
        'AT' => '43', 'SE' => '46', 'NO' => '47', 'DK' => '45', 'FI' => '358', 'PL' => '48', 'PT' => '351',
        'TR' => '90', 'IL' => '972', 'EG' => '20', 'ZA' => '27', 'NG' => '234', 'KE' => '254', 'MA' => '212',
        'BR' => '55', 'MX' => '52', 'AR' => '54', 'CO' => '57', 'CL' => '56', 'PE' => '51', 'RU' => '7',
    ];

    public static function defaultCountry(): string
    {
        return strtoupper((string) (config('services.shopify.default_country') ?: 'IN'));
    }

    /** E.164 ("+14378722294") for a raw phone typed in $country, or null when unusable. */
    public static function toE164(?string $raw, ?string $country = null): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $international = str_starts_with($raw, '+');
        $digits = preg_replace('/\D/', '', $raw);
        if (! $international && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $international = true;
        }
        if (! $international) {
            $iso = strtoupper((string) ($country ?: self::defaultCountry()));
            $dial = self::DIAL_CODES[$iso] ?? self::DIAL_CODES[self::defaultCountry()] ?? '91';
            $national = ltrim($digits, '0');
            // Already carries its country code (e.g. "919876543210" typed without +).
            $digits = (str_starts_with($digits, $dial) && strlen($digits) >= 11) ? $digits : $dial.$national;
        }
        $len = strlen($digits);

        return ($len >= 8 && $len <= 15) ? '+'.$digits : null;
    }

    /** WhatsApp id (digits only) for a stored E.164 / raw phone. */
    public static function toWaId(?string $phone, ?string $country = null): ?string
    {
        $e164 = self::toE164($phone, $country);

        return $e164 ? substr($e164, 1) : null;
    }

    /** Split a wa_id into [country_code, national number] by longest known dial-code prefix. */
    public static function split(string $waId): array
    {
        $codes = array_unique(array_values(self::DIAL_CODES));
        usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($codes as $code) {
            if (str_starts_with($waId, $code) && strlen($waId) > strlen($code) + 5) {
                return [$code, substr($waId, strlen($code))];
            }
        }

        return [null, $waId];
    }

    /** The customer's phone off a Shopify order or checkout payload, in E.164. */
    public static function resolveCustomerPhone(array $source): ?string
    {
        $shipping = $source['shipping_address'] ?? null;
        $billing = $source['billing_address'] ?? null;
        $checkoutCountry = $shipping['country_code'] ?? $billing['country_code'] ?? null;

        $candidates = [
            [$source['phone'] ?? null, $checkoutCountry],
            [$source['customer']['phone'] ?? null, $checkoutCountry],
            [$shipping['phone'] ?? null, $shipping['country_code'] ?? null],
            [$billing['phone'] ?? null, $billing['country_code'] ?? null],
        ];
        foreach ($candidates as [$raw, $country]) {
            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }
            if ($e164 = self::toE164($raw, $country)) {
                return $e164;
            }
        }

        return null;
    }

    /** Last 10 digits — how compliance requests are matched against stored phones. */
    public static function tail(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
    }
}
