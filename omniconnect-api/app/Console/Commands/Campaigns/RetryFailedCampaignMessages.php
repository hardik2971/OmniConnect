<?php

namespace App\Console\Commands\Campaigns;

use App\Services\Campaigns\CampaignRetryService;
use Illuminate\Console\Command;

/** Resends temporarily failed messages of campaigns with auto-retry switched on. Run every five minutes. */
class RetryFailedCampaignMessages extends Command
{
    protected $signature = 'campaigns:retry-failed';

    protected $description = 'Retry campaign messages that failed for a temporary reason';

    public function handle(CampaignRetryService $retries): int
    {
        $this->info('Messages queued for retry: '.$retries->retryDue());

        return self::SUCCESS;
    }
}
