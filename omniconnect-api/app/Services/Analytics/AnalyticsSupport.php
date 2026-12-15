<?php

namespace App\Services\Analytics;

use App\Models\Business;
use App\Support\Tenant;
use App\Support\Timezones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Shared helpers for the analytics services: driver-portable SQL fragments (MySQL in prod,
 * sqlite in tests), date-range parsing in the business timezone, CSV building and duration
 * formatting (ports of utils/csv-helper, utils/format-duration and utils/timezone.util).
 */
class AnalyticsSupport
{
    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    public static function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** Portable COUNT-IF: SUM(CASE WHEN cond THEN 1 ELSE 0 END). */
    public static function countIf(string $condition): string
    {
        return "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END)";
    }

    /** Seconds between two datetime expressions (later - earlier). */
    public static function secondsDiff(string $later, string $earlier): string
    {
        return self::isSqlite()
            ? "((julianday({$later}) - julianday({$earlier})) * 86400.0)"
            : "TIMESTAMPDIFF(SECOND, {$earlier}, {$later})";
    }

    /** 'YYYY-MM-DD' of a UTC datetime column shifted by a fixed offset (business timezone bucket). */
    public static function dayBucket(string $column, int $offsetSeconds): string
    {
        if (self::isSqlite()) {
            $sign = $offsetSeconds >= 0 ? '+' : '-';

            return "strftime('%Y-%m-%d', {$column}, '{$sign}".abs($offsetSeconds)." seconds')";
        }

        return "DATE_FORMAT(DATE_ADD({$column}, INTERVAL {$offsetSeconds} SECOND), '%Y-%m-%d')";
    }

    /** IANA zone check (reference resolveIanaZone): falls back to Asia/Kolkata. */
    public static function resolveZone(?string $zone): string
    {
        if ($zone && ($canonical = Timezones::normalize($zone))) {
            return $canonical;
        }

        return $zone === 'UTC' ? 'UTC' : self::DEFAULT_TIMEZONE;
    }

    public static function businessZone(?string $businessId = null): string
    {
        $businessId ??= Tenant::id();
        $zone = $businessId ? Business::query()->whereKey($businessId)->value('timezone') : null;

        return self::resolveZone($zone);
    }

    /**
     * Parse from_date/to_date (inclusive days, default last 7 days incl. today) in the business
     * timezone. Returns [from, to] as CarbonImmutable in that zone. Throws 400 on bad input / from > to.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    public static function parseRange(array $q, ?string $zone = null): array
    {
        $zone = self::resolveZone($q['timezone'] ?? $zone ?? self::businessZone());
        $now = CarbonImmutable::now($zone);

        try {
            $to = ! empty($q['to_date']) ? CarbonImmutable::parse((string) $q['to_date'], $zone) : $now;
            $from = ! empty($q['from_date']) ? CarbonImmutable::parse((string) $q['from_date'], $zone) : $now->subDays(6);
        } catch (\Throwable) {
            throw new BadRequestHttpException('Invalid date: use YYYY-MM-DD for from_date and to_date.');
        }

        $from = $from->setTimezone($zone)->startOfDay();
        $to = $to->setTimezone($zone)->endOfDay();

        if ($from->greaterThan($to)) {
            throw new BadRequestHttpException('Invalid date range: from_date must be before or equal to to_date.');
        }

        return [$from, $to, $zone];
    }

    /** DB-bound UTC string for a range start. */
    public static function dbFrom(CarbonImmutable $from): string
    {
        return $from->utc()->format('Y-m-d H:i:s');
    }

    /** DB-bound UTC string for an inclusive range end (covers microsecond timestamps). */
    public static function dbTo(CarbonImmutable $to): string
    {
        return $to->utc()->format('Y-m-d H:i:s').'.999999';
    }

    /** Inclusive list of 'YYYY-MM-DD' between two dates (in their own zone). */
    public static function enumerateDates(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        for ($d = $from->startOfDay(); $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** Comma list or array → string[]|null. */
    public static function idList(mixed $value): ?array
    {
        if (is_string($value) && $value !== '') {
            $value = explode(',', $value);
        }
        if (! is_array($value)) {
            return null;
        }
        $ids = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $value)));

        return $ids ?: null;
    }

    public static function toInt(mixed $v): int
    {
        return (int) round((float) ($v ?? 0));
    }

    public static function rate(int $num, int $den): float
    {
        return $den > 0 ? round($num / $den * 100, 2) : 0.0;
    }

    /** 90 → "1m 30s", 3700 → "1h 1m", null → "-" (reference utils/format-duration). */
    public static function formatDuration(int|float|null $seconds): string
    {
        if ($seconds === null || is_nan((float) $seconds)) {
            return '-';
        }
        $s = max(0, (int) round($seconds));
        if ($s < 60) {
            return "{$s}s";
        }
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        $sec = $s % 60;

        return $h > 0 ? "{$h}h {$m}m" : "{$m}m {$sec}s";
    }

    /**
     * RFC-4180 CSV with a UTF-8 BOM (reference utils/csv-helper).
     *
     * @param  array<int, array{key: string, label: string}>  $headers
     */
    public static function toCsv(array $headers, iterable $rows): string
    {
        $cell = function ($value): string {
            if ($value === null) {
                return '';
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $str = (string) $value;
            // A name starting like a formula would run when the file is opened in a spreadsheet.
            if (preg_match('/^(?:[=@\t\r]|[+\-](?![\d.]))/', $str)) {
                $str = "'".$str;
            }

            return preg_match('/[",\r\n]/', $str) ? '"'.str_replace('"', '""', $str).'"' : $str;
        };

        $lines = [implode(',', array_map(fn ($h) => $cell($h['label']), $headers))];
        foreach ($rows as $row) {
            $row = (array) $row;
            $lines[] = implode(',', array_map(fn ($h) => $cell($row[$h['key']] ?? null), $headers));
        }

        return "\u{FEFF}".implode("\r\n", $lines);
    }

    public static function iso(mixed $value): string
    {
        if (! $value) {
            return '';
        }

        return CarbonImmutable::parse($value, 'UTC')->utc()->toIso8601ZuluString();
    }

    public static function frontendUrl(): string
    {
        return rtrim((string) config('services.frontend_url'), '/');
    }

    /** Active members of the current business: [id, name, email, roles]. */
    public static function members(string $businessId): Collection
    {
        return DB::table('business_user as bu')
            ->join('users as u', 'u.id', '=', 'bu.user_id')
            ->where('bu.business_id', $businessId)
            ->where('bu.is_active', true)
            ->where('u.is_active', true)
            ->orderBy('u.name')
            ->get(['u.id', 'u.name', 'u.email', 'bu.roles']);
    }

    public static function firstRole(mixed $roles): string
    {
        $roles = is_string($roles) ? (json_decode($roles, true) ?: []) : (array) $roles;

        return (string) ($roles[0] ?? '');
    }
}
