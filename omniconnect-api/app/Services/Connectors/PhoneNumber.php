<?php

namespace App\Services\Connectors;

/**
 * Phone normalisation for connector inputs → our contacts columns:
 * country_code (dial code digits), phone (national number digits) and wa_id (full international digits).
 */
final class PhoneNumber
{
    /** ITU-T E.164 country calling codes (1–3 digits). */
    private const CODES = [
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

    public static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    /** Splits full international digits into [country_code, national]. */
    public static function split(string $international): array
    {
        $d = self::digits($international);
        foreach ([3, 2, 1] as $len) {
            $cc = substr($d, 0, $len);
            if (in_array($cc, self::CODES, true)) {
                return [$cc, substr($d, $len)];
            }
        }

        return [substr($d, 0, 2), substr($d, 2)];
    }

    /**
     * Resolves a caller-supplied phone (+ optional dial code) to contact columns.
     * "+<digits>" or a long digit string is read as international; a short number is read against
     * $countryCode or, failing that, the default region (services.connector_api.default_country_code, 91).
     *
     * @return array{country_code: string, phone: string, wa_id: string}|null null when not a plausible number
     */
    public static function resolve(?string $phone, ?string $countryCode = null): ?array
    {
        $raw = trim((string) $phone);
        $digits = self::digits($raw);
        $cc = self::digits($countryCode);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $raw = '+'.$digits;
        }

        if (str_starts_with($raw, '+') || ($cc === '' && strlen($digits) > 10)) {
            [$cc, $national] = self::split($digits);
        } elseif ($cc !== '' && str_starts_with($digits, $cc) && strlen($digits) > 10 && strlen($digits) - strlen($cc) >= 6) {
            $national = substr($digits, strlen($cc));
        } else {
            $cc = $cc !== '' ? $cc : self::digits((string) config('services.connector_api.default_country_code', '91'));
            $national = ltrim($digits, '0');
        }

        $waId = $cc.$national;
        if (strlen($national) < 6 || strlen($waId) < 8 || strlen($waId) > 15) {
            return null;
        }

        return ['country_code' => $cc, 'phone' => $national, 'wa_id' => $waId];
    }
}
