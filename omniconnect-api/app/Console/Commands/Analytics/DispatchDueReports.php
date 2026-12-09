<?php

namespace App\Console\Commands\Analytics;

use App\Jobs\Analytics\SendAccountReport;
use App\Jobs\Analytics\SendWeeklyAnalyticsReport;
use App\Models\AccountReportSchedule;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Analytics\ReportScheduleMath;
use App\Services\Analytics\ReportScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Finds due scheduled reports and queues their send jobs (replaces the reference RabbitMQ
 * delayed-message arming + report consumer and the 60s account-report setInterval).
 *  - inbox / calls weekly reports: report_day @ send_time (default 09:00) in the schedule timezone, once per ISO week.
 *  - account reports: day / week / month @ send_time in the schedule timezone (else the business timezone).
 * Run every minute from the scheduler.
 */
class DispatchDueReports extends Command
{
    protected $signature = 'analytics:dispatch-due-reports';

    protected $description = 'Queue due inbox, WhatsApp-calls and account e-mail reports';

    public function handle(ReportScheduleService $schedules): int
    {
        $now = CarbonImmutable::now('UTC');
        $queued = 0;

        foreach (['inbox', 'calls'] as $kind) {
            $model = ReportScheduleService::weeklyModel($kind);
            $model::withoutGlobalScope('business')->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', $now))
                ->orderBy('next_run_at')->limit(500)->get()
                ->each(function ($schedule) use ($kind, $now, $schedules, &$queued) {
                    try {
                        $queued += $this->processWeekly($kind, $schedule, $now, $schedules) ? 1 : 0;
                    } catch (\Throwable $e) {
                        Log::error('Failed to dispatch weekly report', ['kind' => $kind, 'id' => $schedule->id, 'error' => $e->getMessage()]);
                    }
                });
        }

        AccountReportSchedule::withoutGlobalScope('business')->where('is_active', true)
            ->whereNotNull('next_sent_at')->where('next_sent_at', '<=', $now)
            ->limit(100)->get()
            ->each(function (AccountReportSchedule $schedule) use ($now, &$queued) {
                try {
                    $queued += $this->processAccount($schedule, $now) ? 1 : 0;
                } catch (\Throwable $e) {
                    Log::error('Failed to dispatch account report', ['id' => $schedule->id, 'error' => $e->getMessage()]);
                }
            });

        $this->info("Queued {$queued} report(s).");

        return self::SUCCESS;
    }

    private function processWeekly(string $kind, $schedule, CarbonImmutable $now, ReportScheduleService $schedules): bool
    {
        $zone = AnalyticsSupport::resolveZone($schedule->timezone);
        $dueAt = $schedule->next_run_at ? CarbonImmutable::instance($schedule->next_run_at) : null;

        // Un-armed, or missed by more than the grace window (scheduler was down) → just re-arm.
        if (! $dueAt || $dueAt->lessThan($now->subHours(ReportScheduleMath::LATE_GRACE_HOURS))) {
            $schedules->armWeekly($schedule, $now);
            $schedule->save();

            return false;
        }

        // A fresh claim by a previous run still in flight.
        if ($schedule->processing_week_key && ! ReportScheduleMath::isClaimStale($schedule->processing_started_at, $now)) {
            return false;
        }

        $weekKey = ReportScheduleMath::weekKey($dueAt->setTimezone($zone));
        $next = ReportScheduleMath::nextWeeklyDue($schedule->report_day, $zone, $now, $schedule->send_time);
        if (! ReportScheduleMath::unsentForWeek($schedule->last_sent_at, $zone, $weekKey)) {
            $schedule->forceFill(['next_run_at' => $next?->utc()])->save();

            return false;
        }

        // Atomic claim: only the run that still sees the same next_run_at wins.
        $runToken = (string) Str::uuid();
        $claimed = $schedule->newQuery()->withoutGlobalScope('business')
            ->whereKey($schedule->id)->where('next_run_at', $schedule->getRawOriginal('next_run_at'))
            ->update([
                'processing_week_key' => $weekKey,
                'processing_started_at' => $now,
                'run_token' => $runToken,
                'next_run_at' => $next?->utc(),
                'arm_token' => (string) Str::uuid(),
            ]);
        if ($claimed !== 1) {
            return false;
        }

        SendWeeklyAnalyticsReport::dispatch($kind, $schedule->id, $runToken, $weekKey);

        return true;
    }

    private function processAccount(AccountReportSchedule $schedule, CarbonImmutable $now): bool
    {
        $zone = ReportScheduleService::accountZone($schedule);
        [$from, $to] = ReportScheduleMath::accountPeriod($schedule->repeat_every, $zone, $now);
        $next = ReportScheduleMath::accountNextDue($schedule->repeat_every, $schedule->report_day, $zone, $now, $schedule->send_time);

        // Advance first (regardless of send outcome) so a bad row never tight-loops.
        $claimed = AccountReportSchedule::withoutGlobalScope('business')
            ->whereKey($schedule->id)->where('next_sent_at', $schedule->getRawOriginal('next_sent_at'))
            ->update(['next_sent_at' => $next->utc()]);
        if ($claimed !== 1) {
            return false;
        }

        SendAccountReport::dispatch($schedule->id, $from->toDateString(), $to->toDateString(), $zone);

        return true;
    }
}
