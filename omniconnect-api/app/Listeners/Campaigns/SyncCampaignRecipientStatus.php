<?php

namespace App\Listeners\Campaigns;

use App\Events\Domain\MessageStatusUpdated;
use App\Services\Campaigns\CampaignStatsService;

/**
 * Status webhook → campaign/drip recipient row (matched by messages.id or wamid) → campaign counters.
 */
class SyncCampaignRecipientStatus
{
    public function __construct(private CampaignStatsService $stats) {}

    public function handle(MessageStatusUpdated $event): void
    {
        $this->stats->syncFromMessage($event->message, $event->status);
    }
}
