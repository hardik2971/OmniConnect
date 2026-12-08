<?php

namespace App\Support;

/**
 * Phone helpers for WhatsApp ids. A contact is stored as country_code ("91"), phone (national digits)
 * and wa_id (country_code + phone, digits only — the id WhatsApp uses).
 */
class Phone
{
    /** ITU dialing codes (longest first wins when splitting an international number). */
    private const DIAL_CODES = [
        '1', '7', '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49',
        '51', '52', '53', '54', '55', '56', '57', '58', '60', '61', '62', '63', '64', '65', '66', '81', '82', '84', '86',
        '90', '91', '92', '93', '94', '95', '98', '211', '212', '213', '216', '218', '220', '221', '222', '223', '224', '225',
        '226', '227', '228', '229', '230', '231', '232', '233', '234', '235', '236', '237', '238', '239', '240', '241', '242',
        '243', '244', '245', '246', '248', '249', '250', '251', '252', '253', '254', '255', '256', '257', '258', '260', '261',
        '262', '263', '264', '265', '266', '267', '268', '269', '290', '291', '297', '298', '299', '350', '351', '352', '353',
        '354', '355', '356', '357', '358', '359', '370', '371', '372', '373', '374', '375', '376', '377', '378', '380', '381',
        '382', '383', '385', '386', '387', '389', '420', '421', '423', '500', '501', '502', '503', '504', '505', '506', '507',
        '508', '509', '590', '591', '592', '593', '594', '595', '596', '597', '598', '599', '670', '672', '673', '674', '675',
        '676', '677', '678', '679', '680', '681', '682', '683', '685', '686', '687', '688', '689', '690', '691', '692', '850',
        '852', '853', '855', '856', '880', '886', '960', '961', '962', '963', '964', '965', '966', '967', '968', '970', '971',
        '972', '973', '974', '975', '976', '977', '992', '993', '994', '995', '996', '998',
    ];

    /** ISO 3166-1 alpha-2 → dialing code for the regions most used by import files. */
    private const REGIONS = [
        'IN' => '91', 'US' => '1', 'CA' => '1', 'GB' => '44', 'AE' => '971', 'SA' => '966', 'BR' => '55', 'PT' => '351',
        'AU' => '61', 'SG' => '65', 'MY' => '60', 'ID' => '62', 'PH' => '63', 'PK' => '92', 'BD' => '880', 'LK' => '94',
        'NP' => '977', 'DE' => '49', 'FR' => '33', 'ES' => '34', 'IT' => '39', 'NL' => '31', 'MX' => '52', 'ZA' => '27',
        'NG' => '234', 'KE' => '254', 'EG' => '20', 'QA' => '974', 'KW' => '965', 'OM' => '968', 'BH' => '973',
    ];

    public static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value);
    }

    public static function regionDialCode(?string $region): string
    {
        return self::REGIONS[strtoupper((string) $region)] ?? (string) config('services.default_phone_region_code', '91');
    }

    /**
     * Resolves a raw number to [country_code, phone, wa_id, valid].
     * "+44 7700 900123" / "0044…" / "447700900123" (with explicit cc) or a bare national number + default region.
     */
    public static function parse(?string $raw, ?string $countryCode = null, ?string $defaultRegion = null): array
    {
        $raw = trim((string) $raw);
        $cc = self::digits($countryCode);
        $digits = self::digits($raw);
        $international = str_starts_with($raw, '+') || str_starts_with($digits, '00');
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if ($cc !== '') {
            // Explicit country code: strip it if the number repeats it, and a national trunk "0".
            if (str_starts_with($digits, $cc) && strlen($digits) - strlen($cc) >= 6) {
                $digits = substr($digits, strlen($cc));
            }
            $national = ltrim($digits, '0');
        } elseif ($international || (strlen($digits) > 10 && ! str_starts_with($digits, '0'))) {
            [$cc, $national] = self::split($digits);
        } else {
            $cc = self::regionDialCode($defaultRegion);
            $national = ltrim($digits, '0');
        }

        $waId = $cc.$national;
        $valid = $cc !== '' && strlen($national) >= 6 && strlen($waId) >= 8 && strlen($waId) <= 15;

        return ['country_code' => $cc, 'phone' => $national, 'wa_id' => $waId, 'valid' => $valid];
    }

    /** Splits a full international number (digits) into [country_code, national]. */
    public static function split(string $digits): array
    {
        $digits = self::digits($digits);
        foreach ([3, 2, 1] as $len) {
            $prefix = substr($digits, 0, $len);
            if (in_array($prefix, self::DIAL_CODES, true)) {
                return [$prefix, substr($digits, $len)];
            }
        }

        return ['', $digits];
    }

    /** "+91 98765 43210" → "+91******3210" style masking for restricted roles. */
    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $len = strlen($value);

        return $len <= 4 ? str_repeat('*', $len) : str_repeat('*', $len - 4).substr($value, -4);
    }
}
