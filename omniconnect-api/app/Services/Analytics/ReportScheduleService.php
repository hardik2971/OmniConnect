<?php

namespace App\Services\Analytics;

use App\Models\AccountReportSchedule;
use App\Models\CallReportSchedule;
use App\Models\InboxReportSchedule;
use App\Models\User;
use App\Support\Tenant;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * CRUD for the three scheduled-report kinds (ports of the report-schedule parts of
 * inbox-analytics.service, whatsapp-calls-analytics.service and account-report-schedule.service).
 * "Arming" a schedule = stamping next_run_at / next_sent_at; the analytics:dispatch-due-reports
 * command picks due rows up and queues the send jobs.
 */
class ReportScheduleService
{
    /** @return class-string<InboxReportSchedule|CallReportSchedule> */
    public static function weeklyModel(string $kind): string
    {
        return $kind === 'calls' ? CallReportSchedule::class : InboxReportSchedule::class;
    }

    /** Accept "Monday" as well as "monday", "9:30"/"09:30:00" as "09:30", and legacy timezone links (Asia/Calcutta). */
    public static function normalizeDay(\Illuminate\Http\Request $request): void
    {
        if (is_string($request->input('report_day'))) {
            $request->merge(['report_day' => strtolower(trim($request->input('report_day')))]);
        }
        if (is_string($request->input('send_time')) && preg_match('/^(\d{1,2}):(\d{2})(:\d{2})?$/', trim($request->input('send_time')), $m)) {
            $request->merge(['send_time' => str_pad($m[1], 2, '0', STR_PAD_LEFT).':'.$m[2]]);
        }
        if (is_string($request->input('timezone')) && ($tz = Timezones::normalize($request->input('timezone')))) {
            $request->merge(['timezone' => $tz]);
        }
    }

    private static function sendTimeRule(): array
    {
        return ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
    }

    public static function weeklyRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'recipients' => [$req, 'array', 'min:1'],
            'recipients.*' => ['required', 'email:rfc', 'max:255'],
            'report_day' => [$req, 'string', Rule::in(ReportScheduleMath::DAYS)],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:100', Timezones::rule()],
            'send_time' => self::sendTimeRule(),
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function listWeekly(string $kind)
    {
        return self::weeklyModel($kind)::query()->orderByDesc('created_at')->get();
    }

    public function createWeekly(string $kind, array $data, ?User $actor): Model
    {
        $model = self::weeklyModel($kind);
        $schedule = new $model;
        $schedule->fill([
            'created_by' => $actor?->id,
            'recipients' => array_values($data['recipients']),
            'report_day' => strtolower($data['report_day']),
            'timezone' => Timezones::normalize($data['timezone'] ?? null) ?? AnalyticsSupport::businessZone(),
            'send_time' => ($data['send_time'] ?? null) ?: '09:00',
            'is_active' => $data['is_active'] ?? true,
        ]);
        if ($schedule->is_active) {
            $this->armWeekly($schedule);
        }
        $schedule->save();

        return $schedule;
    }

    public function updateWeekly(Model $schedule, array $data): Model
    {
        $timing = false;
        if (isset($data['recipients'])) {
            $schedule->recipients = array_values($data['recipients']);
        }
        if (! empty($data['report_day'])) {
            $timing = $timing || strtolower($data['report_day']) !== $schedule->report_day;
            $schedule->report_day = strtolower($data['report_day']);
        }
        if (! empty($data['timezone'])) {
            $tz = Timezones::normalize($data['timezone']) ?? $data['timezone'];
            $timing = $timing || $tz !== $schedule->timezone;
            $schedule->timezone = $tz;
        }
        if (! empty($data['send_time'])) {
            $timing = $timing || $data['send_time'] !== $schedule->send_time;
            $schedule->send_time = $data['send_time'];
        }
        $activated = false;
        if (array_key_exists('is_active', $data)) {
            $activated = (bool) $data['is_active'] && ! $schedule->is_active;
            $schedule->is_active = (bool) $data['is_active'];
        }

        if (! $schedule->is_active) {
            $schedule->forceFill(['arm_token' => null, 'next_run_at' => null, 'processing_week_key' => null,
                'processing_started_at' => null, 'run_token' => null]);
        } elseif ($timing || $activated || ! $schedule->next_run_at) {
            $this->armWeekly($schedule);
        }
        $schedule->save();

        return $schedule;
    }

    /** Stamp the next future run (report_day @ send_time, default 09:00, in the schedule timezone). */
    public function armWeekly(Model $schedule, $nowUtc = null): void
    {
        $next = ReportScheduleMath::nextWeeklyDue($schedule->report_day, $schedule->timezone ?: AnalyticsSupport::DEFAULT_TIMEZONE, $nowUtc, $schedule->send_time);
        $schedule->forceFill([
            'next_run_at' => $next?->utc(),
            'arm_token' => $next ? (string) \Illuminate\Support\Str::uuid() : null,
        ]);
    }

    // ── Account report schedules ────────────────────────────────────────────

    public static function accountRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'repeat_every' => [$req, 'string', Rule::in(AccountReportSchedule::REPEATS)],
            'report_day' => ['sometimes', 'nullable', 'string', Rule::in(ReportScheduleMath::DAYS)],
            'recipients' => [$req, 'array', 'min:1'],
            'recipients.*' => ['required', 'email:rfc', 'max:255'],
            'send_time' => self::sendTimeRule(),
            'timezone' => ['sometimes', 'nullable', 'string', 'max:100', Timezones::rule()],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** The zone an account schedule fires in: its own, else the business timezone. */
    public static function accountZone(AccountReportSchedule $schedule): string
    {
        return $schedule->timezone ? AnalyticsSupport::resolveZone($schedule->timezone) : AnalyticsSupport::businessZone($schedule->business_id);
    }

    public function listAccount()
    {
        return AccountReportSchedule::query()->orderByDesc('created_at')->get();
    }

    public function createAccount(array $data, ?User $actor): AccountReportSchedule
    {
        $repeat = $data['repeat_every'];
        $day = $repeat === 'week' ? strtolower($data['report_day'] ?? 'monday') : null;
        $this->assertSlotAvailable($repeat, $day);

        $timezone = Timezones::normalize($data['timezone'] ?? null);
        $sendTime = ($data['send_time'] ?? null) ?: '09:00';

        return AccountReportSchedule::create([
            'created_by' => $actor?->id,
            'repeat_every' => $repeat,
            'report_day' => $day,
            'recipients' => array_values($data['recipients']),
            'send_time' => $sendTime,
            'timezone' => $timezone,
            'is_active' => $data['is_active'] ?? true,
            'next_sent_at' => ReportScheduleMath::accountNextDue($repeat, $day, $timezone ?? AnalyticsSupport::businessZone(), null, $sendTime)->utc(),
        ]);
    }

    public function updateAccount(AccountReportSchedule $schedule, array $data): AccountReportSchedule
    {
        $repeat = $data['repeat_every'] ?? $schedule->repeat_every;
        $day = $repeat === 'week' ? strtolower($data['report_day'] ?? $schedule->report_day ?? 'monday') : null;
        if ($repeat !== $schedule->repeat_every || ($repeat === 'week' && $day !== $schedule->report_day)) {
            $this->assertSlotAvailable($repeat, $day, $schedule->id);
        }

        $schedule->fill([
            'repeat_every' => $repeat,
            'report_day' => $day,
            'recipients' => isset($data['recipients']) ? array_values($data['recipients']) : $schedule->recipients,
            'send_time' => ($data['send_time'] ?? null) ?: ($schedule->send_time ?: '09:00'),
            'timezone' => array_key_exists('timezone', $data) ? Timezones::normalize($data['timezone']) : $schedule->timezone,
            'is_active' => $data['is_active'] ?? $schedule->is_active,
        ]);
        $schedule->next_sent_at = ReportScheduleMath::accountNextDue($repeat, $day, self::accountZone($schedule), null, $schedule->send_time)->utc();
        $schedule->save();

        return $schedule;
    }

    /** One daily, one monthly and up to seven weekly (one per weekday) schedules per business. */
    private function assertSlotAvailable(string $repeat, ?string $day, ?string $excludeId = null): void
    {
        $exists = AccountReportSchedule::query()
            ->where('business_id', Tenant::idOrFail())
            ->where('repeat_every', $repeat)
            ->when($repeat === 'week', fn ($q) => $q->where('report_day', $day))
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            ->exists();
        if (! $exists) {
            return;
        }

        $message = match ($repeat) {
            'day' => 'A daily report schedule already exists.',
            'month' => 'A monthly report schedule already exists.',
            default => "A weekly report schedule for {$day} already exists.",
        };

        throw new BadRequestHttpException($message);
    }
}
