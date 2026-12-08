<?php

namespace App\Jobs\Analytics;

use App\Mail\Reports\AccountReportMail;
use App\Models\AccountReportSchedule;
use App\Models\Business;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Analytics\InboxAnalyticsService;
use App\Services\Analytics\ReportScheduleMath;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Builds and e-mails one account summary report (port of account-report-scheduler deliverSchedule).
 * The dispatcher command already advanced next_sent_at; this job sends and stamps last_sent_at.
 */
class SendAccountReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    private const LABEL = ['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly'];

    /** $fromDate/$toDate: inclusive Y-m-d in $zone. */
    public function __construct(public string $scheduleId, public string $fromDate, public string $toDate, public string $zone) {}

    public function handle(InboxAnalyticsService $inbox): void
    {
        $schedule = AccountReportSchedule::withoutGlobalScope('business')->find($this->scheduleId);
        if (! $schedule || ! $schedule->is_active) {
            return;
        }
        $recipients = array_values(array_filter((array) $schedule->recipients));
        if ($recipients) {
            Tenant::run($schedule->business_id, function () use ($schedule, $recipients, $inbox) {
                $q = ['from_date' => $this->fromDate, 'to_date' => $this->toDate, 'timezone' => $this->zone];
                $o = $inbox->overview($q);
                $m = $inbox->messages($q);
                $from = CarbonImmutable::parse($this->fromDate, $this->zone)->startOfDay();
                $to = CarbonImmutable::parse($this->toDate, $this->zone)->endOfDay();
                $newContacts = DB::table('contacts')->where('business_id', $schedule->business_id)
                    ->whereBetween('created_at', [AnalyticsSupport::dbFrom($from), AnalyticsSupport::dbTo($to)])->count();
                $fmt = fn ($s) => AnalyticsSupport::formatDuration($s);

                Mail::to($recipients)->send(new AccountReportMail([
                    'businessCode' => (string) Business::query()->whereKey($schedule->business_id)->value('business_code'),
                    'cadence' => self::LABEL[$schedule->repeat_every] ?? 'Scheduled',
                    'dateRange' => ReportScheduleMath::dateRangeLabel($from, $to),
                    'openedTickets' => $o['opened_tickets'],
                    'solvedTickets' => $o['solved_tickets'],
                    'solvedByBot' => $o['solved_by_bot'],
                    'solvedByOperator' => $o['solved_by_operator'],
                    'openTickets' => $o['open_tickets'],
                    'pendingTickets' => $o['pending_tickets'],
                    'expiredTickets' => $o['expired_tickets'],
                    'missedChats' => $o['missed_chats'],
                    'avgFirstResponseTime' => $fmt($o['average_first_response_time_seconds']),
                    'avgResolutionTime' => $fmt($o['average_resolution_time_seconds']),
                    'messagesSent' => array_sum(array_column($m['sent_received_trend'], 'sent')),
                    'messagesReceived' => array_sum(array_column($m['sent_received_trend'], 'received')),
                    'messagesDelivered' => $m['delivery_status']['delivered'],
                    'messagesRead' => $m['delivery_status']['read'],
                    'messagesFailed' => $m['delivery_status']['failed'],
                    'newContacts' => $newContacts,
                ]));
            });
        }

        $schedule->forceFill(['last_sent_at' => now()])->save();
    }
}
