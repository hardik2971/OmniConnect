<?php

namespace App\Console\Commands\Campaigns;

use App\Services\Campaigns\CampaignCascade;
use Illuminate\Console\Command;

/**
 * Campaigns with fallback channels: moves recipients whose message failed after it left, or whose WhatsApp message
 * wasn't delivered within the campaign's wait, on to their next channel. Run every minute.
 */
class ContinueCampaignFallbacks extends Command
{
    protected $signature = 'campaigns:continue-fallbacks';

    protected $description = 'Send campaign messages on the next channel when the first one did not deliver';

    public function handle(): int
    {
        $this->info('Recipients moved to their next channel: '.CampaignCascade::dispatchDue());

        return self::SUCCESS;
    }
}
