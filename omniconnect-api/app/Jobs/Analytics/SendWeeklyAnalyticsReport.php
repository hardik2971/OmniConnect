<?php

namespace App\Jobs\Analytics;

use App\Mail\Reports\InboxReportMail;
use App\Mail\Reports\WhatsAppCallsReportMail;
use App\Models\Business;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Analytics\InboxAnalyticsService;
use App\Services\Analytics\ReportScheduleMath;
use App\Services\Analytics\ReportScheduleService;
use App\Services\Analytics\WhatsAppCallsAnalyticsService;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Builds and e-mails one weekly inbox / WhatsApp-calls report (port of the report-consumer +
 * processInboxReportJob / processCallReportJob). The dispatcher command has already claimed the
 * run (run_token + processing_week_key); this job sends, stamps last_sent_at and releases the claim.
 */
class SendWeeklyAnalyticsReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public string $kind, public string $scheduleId, public string $runToken, public string $weekKey) {}

    public function handle(InboxAnalyticsService $inbox, WhatsAppCallsAnalyticsService $calls): void
    {
        $model = ReportScheduleService::weeklyModel($this->kind);
        $schedule = $model::withoutGlobalScope('business')->find($this->scheduleId);
        if (! $schedule || ! $schedule->is_active || $schedule->run_token !== $this->runToken) {
            return; // deleted, paused or claim taken over
        }
        $zone = AnalyticsSupport::resolveZone($schedule->timezone);
        if (! ReportScheduleMath::unsentForWeek($schedule->last_sent_at, $zone, $this->weekKey)) {
            $this->releaseClaim($schedule);

            return;
        }

        $recipients = array_values(array_filter((array) $schedule->recipients));
        if ($recipients) {
            Tenant::run($schedule->business_id, function () use ($schedule, $zone, $recipients, $inbox, $calls) {
                [$from, $to] = ReportScheduleMath::weeklyPeriod($zone);
                $q = ['from_date' => $from->toDateString(), 'to_date' => $to->toDateString(), 'timezone' => $zone];
                $values = [
                    'businessCode' => (string) Business::query()->whereKey($schedule->business_id)->value('business_code'),
                    'dateRange' => ReportScheduleMath::dateRangeLabel($from, $to),
                ];
                $fmt = fn ($s) => AnalyticsSupport::formatDuration($s);

                if ($this->kind === 'calls') {
                    $o = $calls->overview($q);
                    $csv = $calls->export($q, 'call_level');
                    $mail = new WhatsAppCallsReportMail($values + [
                        'totalCallVolume' => $o['total_call_volume'],
                        'outboundAttempted' => $o['outbound_attempted_calls'],
                        'outboundConnected' => $o['outbound_connected_calls'],
                        'inboundAnswered' => $o['inbound_answered_calls'],
                        'missedCalls' => $o['missed_calls'],
                        'avgCallDuration' => $fmt($o['average_call_duration_seconds']),
                        'totalCallDuration' => $fmt($o['total_call_duration_seconds']),
                        'outboundConnectionRate' => $o['outbound_connection_rate'].'%',
                        'inboundMissedRate' => $o['inbound_missed_rate'].'%',
                    ], $csv['csv'], $csv['filename']);
                } else {
                    $o = $inbox->overview($q);
                    $csv = $inbox->export($q, 'ticket_level');
                    $mail = new InboxReportMail($values + [
                        'openTickets' => $o['open_tickets'],
                        'pendingTickets' => $o['pending_tickets'],
                        'solvedTickets' => $o['solved_tickets'],
                        'expiredTickets' => $o['expired_tickets'],
                        'missedChats' => $o['missed_chats'],
                        'avgFirstResponseTime' => $fmt($o['average_first_response_time_seconds']),
                        'avgResolutionTime' => $fmt($o['average_resolution_time_seconds']),
                    ], $csv['csv'], $csv['filename']);
                }

                Mail::to($recipients)->send($mail);
            });
        } else {
            Log::warning('Weekly analytics report schedule has no recipients', ['kind' => $this->kind, 'id' => $schedule->id]);
        }

        $schedule->forceFill(['last_sent_at' => now()])->save();
        $this->releaseClaim($schedule);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('Weekly analytics report failed', ['kind' => $this->kind, 'id' => $this->scheduleId, 'error' => $e->getMessage()]);
        $model = ReportScheduleService::weeklyModel($this->kind);
        $schedule = $model::withoutGlobalScope('business')->find($this->scheduleId);
        if ($schedule && $schedule->run_token === $this->runToken) {
            $this->releaseClaim($schedule);
        }
    }

    private function releaseClaim($schedule): void
    {
        $schedule->forceFill(['processing_week_key' => null, 'processing_started_at' => null, 'run_token' => null])->save();
    }
}
