<?php

namespace App\Support;

/**
 * IANA timezone helpers. Browsers (ICU) still report legacy link names such as "Asia/Calcutta"
 * while PHP's canonical list only has "Asia/Kolkata"; every timezone the API stores goes through
 * normalize() so either spelling is accepted and the canonical one is kept.
 */
class Timezones
{
    /** IANA "backward" links → canonical zone. */
    public const ALIASES = [
        'Africa/Asmera' => 'Africa/Nairobi', 'Africa/Timbuktu' => 'Africa/Abidjan',
        'America/Argentina/ComodRivadavia' => 'America/Argentina/Catamarca', 'America/Atka' => 'America/Adak',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires', 'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Coral_Harbour' => 'America/Panama', 'America/Cordoba' => 'America/Argentina/Cordoba',
        'America/Ensenada' => 'America/Tijuana', 'America/Fort_Wayne' => 'America/Indiana/Indianapolis',
        'America/Godthab' => 'America/Nuuk', 'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Jujuy' => 'America/Argentina/Jujuy', 'America/Knox_IN' => 'America/Indiana/Knox',
        'America/Louisville' => 'America/Kentucky/Louisville', 'America/Mendoza' => 'America/Argentina/Mendoza',
        'America/Montreal' => 'America/Toronto', 'America/Nipigon' => 'America/Toronto',
        'America/Pangnirtung' => 'America/Iqaluit', 'America/Porto_Acre' => 'America/Rio_Branco',
        'America/Rainy_River' => 'America/Winnipeg', 'America/Rosario' => 'America/Argentina/Cordoba',
        'America/Santa_Isabel' => 'America/Tijuana', 'America/Shiprock' => 'America/Denver',
        'America/Thunder_Bay' => 'America/Toronto', 'America/Virgin' => 'America/Puerto_Rico',
        'America/Yellowknife' => 'America/Edmonton', 'Antarctica/South_Pole' => 'Pacific/Auckland',
        'Asia/Ashkhabad' => 'Asia/Ashgabat', 'Asia/Calcutta' => 'Asia/Kolkata', 'Asia/Chongqing' => 'Asia/Shanghai',
        'Asia/Chungking' => 'Asia/Shanghai', 'Asia/Dacca' => 'Asia/Dhaka', 'Asia/Harbin' => 'Asia/Shanghai',
        'Asia/Istanbul' => 'Europe/Istanbul', 'Asia/Kashgar' => 'Asia/Urumqi', 'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Macao' => 'Asia/Macau', 'Asia/Rangoon' => 'Asia/Yangon', 'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'Asia/Tel_Aviv' => 'Asia/Jerusalem', 'Asia/Thimbu' => 'Asia/Thimphu', 'Asia/Ujung_Pandang' => 'Asia/Makassar',
        'Asia/Ulan_Bator' => 'Asia/Ulaanbaatar', 'Atlantic/Faeroe' => 'Atlantic/Faroe', 'Atlantic/Jan_Mayen' => 'Europe/Berlin',
        'Australia/ACT' => 'Australia/Sydney', 'Australia/Canberra' => 'Australia/Sydney', 'Australia/Currie' => 'Australia/Hobart',
        'Australia/LHI' => 'Australia/Lord_Howe', 'Australia/North' => 'Australia/Darwin', 'Australia/NSW' => 'Australia/Sydney',
        'Australia/Queensland' => 'Australia/Brisbane', 'Australia/South' => 'Australia/Adelaide',
        'Australia/Tasmania' => 'Australia/Hobart', 'Australia/Victoria' => 'Australia/Melbourne',
        'Australia/West' => 'Australia/Perth', 'Australia/Yancowinna' => 'Australia/Broken_Hill',
        'Brazil/Acre' => 'America/Rio_Branco', 'Brazil/DeNoronha' => 'America/Noronha', 'Brazil/East' => 'America/Sao_Paulo',
        'Brazil/West' => 'America/Manaus', 'Canada/Atlantic' => 'America/Halifax', 'Canada/Central' => 'America/Winnipeg',
        'Canada/Eastern' => 'America/Toronto', 'Canada/Mountain' => 'America/Edmonton', 'Canada/Newfoundland' => 'America/St_Johns',
        'Canada/Pacific' => 'America/Vancouver', 'Canada/Saskatchewan' => 'America/Regina', 'Canada/Yukon' => 'America/Whitehorse',
        'Chile/Continental' => 'America/Santiago', 'Chile/EasterIsland' => 'Pacific/Easter', 'Cuba' => 'America/Havana',
        'Egypt' => 'Africa/Cairo', 'Eire' => 'Europe/Dublin', 'Europe/Belfast' => 'Europe/London', 'Europe/Kiev' => 'Europe/Kyiv',
        'Europe/Nicosia' => 'Asia/Nicosia', 'Europe/Tiraspol' => 'Europe/Chisinau', 'Europe/Uzhgorod' => 'Europe/Kyiv',
        'Europe/Zaporozhye' => 'Europe/Kyiv', 'GB' => 'Europe/London', 'GB-Eire' => 'Europe/London', 'Hongkong' => 'Asia/Hong_Kong',
        'Iceland' => 'Atlantic/Reykjavik', 'Iran' => 'Asia/Tehran', 'Israel' => 'Asia/Jerusalem', 'Jamaica' => 'America/Jamaica',
        'Japan' => 'Asia/Tokyo', 'Kwajalein' => 'Pacific/Kwajalein', 'Libya' => 'Africa/Tripoli',
        'Mexico/BajaNorte' => 'America/Tijuana', 'Mexico/BajaSur' => 'America/Mazatlan', 'Mexico/General' => 'America/Mexico_City',
        'Navajo' => 'America/Denver', 'NZ' => 'Pacific/Auckland', 'NZ-CHAT' => 'Pacific/Chatham',
        'Pacific/Enderbury' => 'Pacific/Kanton', 'Pacific/Johnston' => 'Pacific/Honolulu', 'Pacific/Ponape' => 'Pacific/Pohnpei',
        'Pacific/Samoa' => 'Pacific/Pago_Pago', 'Pacific/Truk' => 'Pacific/Chuuk', 'Pacific/Yap' => 'Pacific/Chuuk',
        'Poland' => 'Europe/Warsaw', 'Portugal' => 'Europe/Lisbon', 'PRC' => 'Asia/Shanghai', 'ROC' => 'Asia/Taipei',
        'ROK' => 'Asia/Seoul', 'Singapore' => 'Asia/Singapore', 'Turkey' => 'Europe/Istanbul', 'W-SU' => 'Europe/Moscow',
        'US/Alaska' => 'America/Anchorage', 'US/Aleutian' => 'America/Adak', 'US/Arizona' => 'America/Phoenix',
        'US/Central' => 'America/Chicago', 'US/East-Indiana' => 'America/Indiana/Indianapolis', 'US/Eastern' => 'America/New_York',
        'US/Hawaii' => 'Pacific/Honolulu', 'US/Indiana-Starke' => 'America/Indiana/Knox', 'US/Michigan' => 'America/Detroit',
        'US/Mountain' => 'America/Denver', 'US/Pacific' => 'America/Los_Angeles', 'US/Samoa' => 'Pacific/Pago_Pago',
        'Etc/UTC' => 'UTC', 'Etc/UCT' => 'UTC', 'Etc/Universal' => 'UTC', 'Etc/Zulu' => 'UTC', 'UCT' => 'UTC',
        'Universal' => 'UTC', 'Zulu' => 'UTC', 'Etc/GMT' => 'UTC', 'Etc/GMT+0' => 'UTC', 'Etc/GMT-0' => 'UTC',
        'Etc/GMT0' => 'UTC', 'Etc/Greenwich' => 'UTC', 'GMT' => 'UTC', 'GMT+0' => 'UTC', 'GMT-0' => 'UTC', 'GMT0' => 'UTC',
        'Greenwich' => 'UTC',
    ];

    private static ?array $canonical = null;

    private static ?array $all = null;

    /** @return list<string> PHP's canonical identifiers (includes Asia/Kolkata, never Asia/Calcutta). */
    public static function canonical(): array
    {
        return self::$canonical ??= \DateTimeZone::listIdentifiers();
    }

    /** Canonical IANA name for $zone (legacy links resolved, case-insensitive), or null when it is not a timezone. */
    public static function normalize(?string $zone): ?string
    {
        $zone = trim((string) $zone);
        if ($zone === '') {
            return null;
        }
        if (in_array($zone, self::canonical(), true)) {
            return $zone;
        }
        if (isset(self::ALIASES[$zone])) {
            return self::ALIASES[$zone];
        }

        self::$all ??= array_change_key_case(array_flip(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC)));
        $lower = strtolower($zone);
        foreach (self::ALIASES as $alias => $target) {
            if (strtolower($alias) === $lower) {
                return $target;
            }
        }
        foreach (self::canonical() as $id) {
            if (strtolower($id) === $lower) {
                return $id;
            }
        }
        // Remaining valid legacy names (e.g. Etc/GMT+5, EST5EDT) are real zones: keep them.
        foreach (array_keys(self::$all) as $id) {
            if ($id === $lower) {
                return (new \DateTimeZone($zone))->getName();
            }
        }

        return null;
    }

    /** Validation rule: any canonical IANA name or legacy alias. Pair with normalize() before storing. */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if ($value !== null && $value !== '' && (! is_string($value) || self::normalize($value) === null)) {
                $fail('The :attribute must be a valid IANA timezone, such as Asia/Kolkata.');
            }
        };
    }
}
