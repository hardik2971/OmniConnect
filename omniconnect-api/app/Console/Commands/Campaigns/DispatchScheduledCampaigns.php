<?php

namespace App\Console\Commands\Campaigns;

use App\Services\Campaigns\CampaignService;
use Illuminate\Console\Command;

/** Starts every scheduled campaign (broadcast or drip) whose scheduled_at has passed. Run every minute. */
class DispatchScheduledCampaigns extends Command
{
    protected $signature = 'campaigns:dispatch-scheduled';

    protected $description = 'Dispatch scheduled campaigns that are due';

    public function handle(): int
    {
        $this->info('Campaigns started: '.CampaignService::dispatchDue());

        return self::SUCCESS;
    }
}
