<?php

namespace App\Console\Commands\Campaigns;

use App\Jobs\Campaigns\DispatchCampaign;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Services\Campaigns\CampaignDispatcher;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Backstop for broadcasts left in `sending` (port of campaign-queue-reaper.service — with Laravel's
 * database queue there are no per-campaign queues to delete, so the reaper repairs the campaign
 * instead): a campaign idle for the grace period is closed when nothing is left to send, otherwise
 * its stranded queued rows are released and re-dispatched. Run every 15 minutes.
 */
class ReapStuckCampaigns extends Command
{
    protected $signature = 'campaigns:reap-stuck {--minutes=15 : Idle minutes before a sending campaign is considered stuck}';

    protected $description = 'Finalize or re-dispatch broadcast campaigns stuck in sending';

    public const BATCH = 200;

    public function handle(CampaignDispatcher $dispatcher): int
    {
        $cutoff = now()->subMinutes(max(1, (int) $this->option('minutes')));
        $stuck = Campaign::query()->withoutGlobalScope('business')
            ->where('status', Campaign::STATUS_SENDING)->where('campaign_type', Campaign::TYPE_SINGLE_SEND)
            ->where('updated_at', '<', $cutoff)->orderBy('updated_at')->limit(self::BATCH)->get(['id', 'business_id']);

        $closed = 0;
        $requeued = 0;
        foreach ($stuck as $campaign) {
            Tenant::run($campaign->business_id, function () use ($campaign, $dispatcher, $cutoff, &$closed, &$requeued) {
                if ($dispatcher->finalizeIfComplete($campaign->id)) {
                    $closed++;

                    return;
                }
                $recentActivity = CampaignContact::query()->where('campaign_id', $campaign->id)->where('updated_at', '>=', $cutoff)->exists();
                if ($recentActivity) {
                    return;
                }
                CampaignContact::query()->where('campaign_id', $campaign->id)->where('status', CampaignContact::STATUS_QUEUED)
                    ->update(['status' => CampaignContact::STATUS_PENDING]);
                Campaign::query()->whereKey($campaign->id)->update(['updated_at' => now()]);
                DispatchCampaign::dispatch($campaign->business_id, $campaign->id);
                $requeued++;
            });
        }

        $this->info("Stuck campaigns: {$stuck->count()}, closed: {$closed}, re-dispatched: {$requeued}");

        return self::SUCCESS;
    }
}
