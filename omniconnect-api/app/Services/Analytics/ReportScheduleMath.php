<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Timezone-aware scheduling math shared by every scheduled report (port of utils/report-schedule.util.ts).
 * Reports fire at SEND_HOUR (09:00) local time; the ISO week is the dedup unit for weekly reports.
 */
class ReportScheduleMath
{
    public const SEND_HOUR = 9;

    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** How long a processing claim is honoured before another run may take it over. */
    public const CLAIM_TIMEOUT_MINUTES = 30;

    /** A due run later than this (scheduler was down) is skipped and re-armed instead of sent late. */
    public const LATE_GRACE_HOURS = 6;

    public static function weekdayIndex(?string $day): ?int
    {
        $i = array_search(strtolower((string) $day), self::DAYS, true);

        return $i === false ? null : $i + 1; // ISO: Monday = 1 … Sunday = 7
    }

    /** "2026-W23" (ISO week-year + week number). */
    public static function weekKey(CarbonInterface $dt): string
    {
        return $dt->isoWeekYear().'-W'.$dt->isoWeek();
    }

    /** Next FUTURE occurrence of $reportDay at 09:00 in $zone (returned in that zone), or null when invalid. */
    public static function nextWeeklyDue(string $reportDay, string $zone, ?CarbonInterface $nowUtc = null): ?CarbonImmutable
    {
        $idx = self::weekdayIndex($reportDay);
        if (! $idx) {
            return null;
        }
        $now = CarbonImmutable::instance($nowUtc ?? now())->setTimezone(AnalyticsSupport::resolveZone($zone));
        $candidate = $now->startOfWeek(CarbonInterface::MONDAY)->addDays($idx - 1)->setTime(self::SEND_HOUR, 0);
        if ($candidate->lessThanOrEqualTo($now)) {
            $candidate = $candidate->addWeek();
        }

        return $candidate;
    }

    /** Previous 7 completed days (ending yesterday) in $zone. @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public static function weeklyPeriod(string $zone, ?CarbonInterface $nowUtc = null): array
    {
        $now = CarbonImmutable::instance($nowUtc ?? now())->setTimezone(AnalyticsSupport::resolveZone($zone));
        $end = $now->subDay()->endOfDay();

        return [$end->subDays(6)->startOfDay(), $end];
    }

    /**
     * Next FUTURE fire time of an account report at 09:00 in $zone:
     * day → today/tomorrow, week → next $reportDay, month → the 1st of this/next month.
     */
    public static function accountNextDue(string $repeat, ?string $reportDay, string $zone, ?CarbonInterface $nowUtc = null): CarbonImmutable
    {
        $zone = AnalyticsSupport::resolveZone($zone);
        $now = CarbonImmutable::instance($nowUtc ?? now())->setTimezone($zone);

        if ($repeat === 'week') {
            return self::nextWeeklyDue($reportDay ?: 'monday', $zone, $now) ?? $now->addDay();
        }
        if ($repeat === 'day') {
            $c = $now->setTime(self::SEND_HOUR, 0);

            return $c->lessThanOrEqualTo($now) ? $c->addDay() : $c;
        }
        $c = $now->startOfMonth()->setTime(self::SEND_HOUR, 0);

        return $c->lessThanOrEqualTo($now) ? $c->addMonthNoOverflow() : $c;
    }

    /**
     * The completed reporting window that just ended, in $zone:
     * day → yesterday, week → previous 7 days ending yesterday, month → previous calendar month.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function accountPeriod(string $repeat, string $zone, ?CarbonInterface $nowUtc = null): array
    {
        $now = CarbonImmutable::instance($nowUtc ?? now())->setTimezone(AnalyticsSupport::resolveZone($zone));
        if ($repeat === 'month') {
            $last = $now->startOfMonth()->subMonthNoOverflow();

            return [$last->startOfMonth(), $last->endOfMonth()];
        }
        $end = $now->subDay()->endOfDay();

        return [$end->subDays($repeat === 'week' ? 6 : 0)->startOfDay(), $end];
    }

    /** True when the schedule has NOT been sent during ISO week $weekKey (evaluated in $zone). */
    public static function unsentForWeek(?CarbonInterface $lastSentAt, string $zone, string $weekKey): bool
    {
        if (! $lastSentAt) {
            return true;
        }

        return self::weekKey(CarbonImmutable::instance($lastSentAt)->setTimezone(AnalyticsSupport::resolveZone($zone))) !== $weekKey;
    }

    public static function isClaimStale(?CarbonInterface $startedAt, ?CarbonInterface $now = null): bool
    {
        return ! $startedAt || $startedAt->lessThan(($now ?? now())->copy()->subMinutes(self::CLAIM_TIMEOUT_MINUTES));
    }

    /** "01 Jun 2026 – 07 Jun 2026" */
    public static function dateRangeLabel(CarbonInterface $from, CarbonInterface $to): string
    {
        return $from->format('d M Y').' – '.$to->format('d M Y');
    }
}
