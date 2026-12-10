<?php

namespace App\Services\Campaigns;

use App\Jobs\Campaigns\DispatchCampaign;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\DripRecipient;
use App\Models\DripRecipientMessage;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic retries for campaigns with `auto_retry_enabled`. Only temporary failures are retried, at
 * most once per DELAYS_MINUTES entry, each delay counted from the last failure (about 17 hours in total).
 * `auto_retry_until`, when set, is the last day (in the campaign's timezone) a retry may go out.
 */
class CampaignRetryService
{
    /**
     * SEND_FAILED = WhatsApp could not be reached; the rest are Meta's throttling / service-unavailable codes.
     * Permanent rejections (bad number, opted out, template or policy errors) must never be resent.
     */
    public const TEMPORARY_ERROR_CODES = ['SEND_FAILED', '2', '4', '80007', '130429', '131000', '131016', '131056', '131057', '133004'];

    /** Wait before retry 1, 2, 3 and 4. */
    public const DELAYS_MINUTES = [15, 60, 240, 720];

    /** Older failures are left alone, so a past campaign is never resent out of the blue. */
    public const MAX_FAILURE_AGE_HOURS = 24;

    public const BATCH = 200;

    public function __construct(
        private CampaignStatsService $stats,
        private DripCampaignService $drips,
    ) {}

    /** Retry every due delivery (all tenants). Returns how many were queued again. */
    public function retryDue(): int
    {
        $broadcasts = $this->due(CampaignContact::query()->withoutGlobalScope('business'))->select('campaign_id');
        $journeys = DripRecipient::query()->withoutGlobalScope('business')->select('campaign_id')
            ->where('status', DripRecipient::STATUS_FAILED)
            ->whereIn('id', $this->due(DripRecipientMessage::query()->withoutGlobalScope('business'))->select('drip_recipient_id'));

        $campaigns = Campaign::query()->withoutGlobalScope('business')->where('auto_retry_enabled', true)
            // Coarse cut; withinRetryPeriod() applies the campaign's own timezone.
            ->where(fn ($q) => $q->whereNull('auto_retry_until')->orWhere('auto_retry_until', '>=', now()->subDays(2)))
            ->where(fn ($q) => $q
                // A broadcast still sending is retried once it closes: re-dispatching it would re-chunk queued rows.
                ->where(fn ($w) => $w->where('campaign_type', Campaign::TYPE_SINGLE_SEND)
                    ->whereIn('status', [Campaign::STATUS_SENT, Campaign::STATUS_FAILED])->whereIn('id', $broadcasts))
                ->orWhere(fn ($w) => $w->where('campaign_type', Campaign::TYPE_DRIP)
                    ->whereIn('status', [Campaign::STATUS_SENDING, Campaign::STATUS_SENT, Campaign::STATUS_FAILED])->whereIn('id', $journeys)))
            ->orderBy('updated_at')->limit(self::BATCH)->get();

        $total = 0;
        foreach ($campaigns as $campaign) {
            try {
                $total += Tenant::run($campaign->business_id, fn () => $this->retryCampaign($campaign));
            } catch (\Throwable $e) {
                Log::error('Campaign auto-retry failed', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
            }
        }

        return $total;
    }

    private function retryCampaign(Campaign $campaign): int
    {
        if (! $this->withinRetryPeriod($campaign) || ! Business::query()->find($campaign->business_id)?->isChannelConnected()) {
            return 0;
        }
        $requeued = $campaign->isDrip()
            ? $this->drips->autoRetry($campaign, fn (Builder $q) => $this->due($q))
            : $this->retryBroadcast($campaign);
        if ($requeued) {
            Log::info('Campaign auto-retry queued', ['campaign_id' => $campaign->id, 'recipients' => $requeued]);
        }

        return $requeued;
    }

    private function retryBroadcast(Campaign $campaign): int
    {
        $requeued = DB::transaction(function () use ($campaign) {
            // Claim the closed campaign first, so a manual resend and this job never both queue it.
            $claimed = Campaign::query()->whereKey($campaign->id)->whereIn('status', [Campaign::STATUS_SENT, Campaign::STATUS_FAILED])
                ->update(['status' => Campaign::STATUS_SENDING, 'completed_at' => null]);
            if (! $claimed) {
                return 0;
            }
            $rows = $this->due(CampaignContact::query()->where('campaign_id', $campaign->id))->update([
                'status' => CampaignContact::STATUS_PENDING, 'error_code' => null, 'error_message' => null, 'failed_at' => null,
                'retry_count' => DB::raw('retry_count + 1'),
            ]);
            if (! $rows) {
                Campaign::query()->whereKey($campaign->id)->update(['status' => $campaign->status, 'completed_at' => $campaign->completed_at]);
            }

            return $rows;
        });
        if ($requeued) {
            $this->stats->refreshStats($campaign->id);
            DispatchCampaign::dispatch($campaign->business_id, $campaign->id);
        }

        return $requeued;
    }

    /** Failed deliveries with a temporary error whose next retry time has come. */
    private function due(Builder $q): Builder
    {
        return $q->where('status', 'failed')
            ->where('failed_at', '>', now()->subHours(self::MAX_FAILURE_AGE_HOURS))
            ->whereIn('error_code', self::TEMPORARY_ERROR_CODES)
            ->where(function ($w) {
                foreach (self::DELAYS_MINUTES as $attempt => $minutes) {
                    $w->orWhere(fn ($x) => $x->where('retry_count', $attempt)->where('failed_at', '<=', now()->subMinutes($minutes)));
                }
            });
    }

    private function withinRetryPeriod(Campaign $campaign): bool
    {
        if (! $campaign->auto_retry_until) {
            return true;
        }
        $tz = trim((string) $campaign->timezone) ?: config('app.timezone');

        return Carbon::parse($campaign->auto_retry_until->toDateString(), $tz)->endOfDay()->isFuture();
    }
}
