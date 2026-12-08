<?php

namespace App\Console\Commands\Campaigns;

use App\Services\Campaigns\DripCampaignService;
use Illuminate\Console\Command;

/** Closes stranded drip journeys and re-tallies their campaigns (port of drip-reconcile-scheduler). Run every 15 minutes. */
class ReconcileDripRecipients extends Command
{
    protected $signature = 'drips:reconcile';

    protected $description = 'Close stranded drip recipients and finalize their campaigns';

    public function handle(): int
    {
        $this->info('Stranded drip recipients closed: '.DripCampaignService::reconcileStranded());

        return self::SUCCESS;
    }
}
