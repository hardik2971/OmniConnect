<?php

namespace App\Services\Campaigns;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Step timing for drips and sequences (port of utils/drip-schedule.util): delay from an anchor,
 * then align to the allowed weekdays (Sunday=1 … Saturday=7) and the daily send-between window,
 * all in the campaign's wall-clock timezone. A step is array|object with delay_value, delay_unit,
 * send_between_start, send_between_end, days_of_week.
 */
class DripSchedule
{
    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    public static function computeNextSendAt(CarbonInterface $anchor, array|object $step, ?string $tz = null): CarbonImmutable
    {
        $tz = self::tz($tz);
        $s = self::normalize($step);
        $candidate = self::addDelay(CarbonImmutable::instance($anchor), $s['delay_value'], $s['delay_unit']);

        if ($s['days_of_week']) {
            $candidate = self::moveToAllowedWeekday($candidate, $s['days_of_week'], $tz);
        }
        if ($s['send_between_start'] && $s['send_between_end']) {
            $candidate = self::applySendWindow($candidate, $s['send_between_start'], $s['send_between_end'], $tz);
            if ($s['days_of_week']) {
                $candidate = self::moveToAllowedWeekday($candidate, $s['days_of_week'], $tz);
            }
        }

        return $candidate->utc();
    }

    /** Move forward to the first allowed instant without adding the delay again. */
    public static function alignToStepSchedule(CarbonInterface $at, array|object $step, ?string $tz = null): CarbonImmutable
    {
        $tz = self::tz($tz);
        $s = self::normalize($step);
        $candidate = CarbonImmutable::instance($at);

        for ($i = 0; $i < 8; $i++) {
            $before = $candidate->getTimestamp();
            if ($s['days_of_week']) {
                $candidate = self::moveToAllowedWeekday($candidate, $s['days_of_week'], $tz);
            }
            if ($s['send_between_start'] && $s['send_between_end']) {
                $candidate = self::applySendWindow($candidate, $s['send_between_start'], $s['send_between_end'], $tz);
            }
            if ($candidate->getTimestamp() === $before) {
                break;
            }
        }

        return $candidate->utc();
    }

    /** True when $at falls inside the step's weekdays and send-between window (if configured). */
    public static function isWithinStepSchedule(CarbonInterface $at, array|object $step, ?string $tz = null): bool
    {
        $tz = self::tz($tz);
        $s = self::normalize($step);
        $local = CarbonImmutable::instance($at)->setTimezone($tz);

        if ($s['days_of_week'] && ! in_array($local->dayOfWeek + 1, $s['days_of_week'], true)) {
            return false;
        }
        if (! $s['send_between_start'] || ! $s['send_between_end']) {
            return true;
        }
        $start = self::parseTime($s['send_between_start']);
        $end = self::parseTime($s['send_between_end']);
        if ($start === null || $end === null) {
            return true;
        }
        $current = $local->hour * 60 + $local->minute;

        return $current >= $start && $current <= $end;
    }

    public static function delaySecondsUntil(CarbonInterface $target): int
    {
        return max(0, (int) ceil(CarbonImmutable::now()->diffInSeconds($target, false)));
    }

    private static function tz(?string $tz): string
    {
        $tz = trim((string) $tz);
        if ($tz === '') {
            return self::DEFAULT_TIMEZONE;
        }
        try {
            new \DateTimeZone($tz);

            return $tz;
        } catch (\Throwable) {
            return self::DEFAULT_TIMEZONE;
        }
    }

    private static function normalize(array|object $step): array
    {
        $get = fn (string $k) => is_array($step) ? ($step[$k] ?? null) : ($step->{$k} ?? null);
        $days = $get('days_of_week');
        $days = is_array($days) ? array_values(array_map('intval', $days)) : [];

        return [
            'delay_value' => (int) ($get('delay_value') ?? 0),
            'delay_unit' => (string) ($get('delay_unit') ?? 'minutes'),
            'send_between_start' => $get('send_between_start') ? (string) $get('send_between_start') : null,
            'send_between_end' => $get('send_between_end') ? (string) $get('send_between_end') : null,
            'days_of_week' => $days,
        ];
    }

    private static function addDelay(CarbonImmutable $date, int $value, string $unit): CarbonImmutable
    {
        return match ($unit) {
            'days' => $date->addDays($value),
            'hours' => $date->addHours($value),
            default => $date->addMinutes($value),
        };
    }

    /** Minutes since midnight for "HH:MM[:SS]", or null when unparseable. */
    private static function parseTime(string $time): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($time), $m)) {
            return null;
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    private static function moveToAllowedWeekday(CarbonImmutable $date, array $allowed, string $tz): CarbonImmutable
    {
        $candidate = $date->setTimezone($tz);
        for ($i = 0; $i < 8; $i++) {
            if (in_array($candidate->dayOfWeek + 1, $allowed, true)) {
                return $candidate;
            }
            $candidate = $candidate->addDay()->startOfDay()->addMinute();
        }

        return $candidate;
    }

    private static function applySendWindow(CarbonImmutable $date, string $start, string $end, string $tz): CarbonImmutable
    {
        $startMin = self::parseTime($start);
        $endMin = self::parseTime($end);
        if ($startMin === null || $endMin === null) {
            return $date;
        }
        $local = $date->setTimezone($tz);
        $current = $local->hour * 60 + $local->minute;

        if ($current < $startMin) {
            return $local->startOfDay()->addMinutes($startMin);
        }
        if ($current > $endMin) {
            return $local->addDay()->startOfDay()->addMinutes($startMin);
        }

        return $date;
    }
}
