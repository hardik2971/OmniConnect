<?php

namespace App\Jobs\Campaigns;

use App\Services\Campaigns\CampaignCascade;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Sends one batch of watched campaign recipients on their next channel. Each row is claimed, so a rerun sends nothing twice. */
class ContinueCampaignFallback implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    /** @param string[] $recipientIds campaign_contacts ids */
    public function __construct(
        public string $businessId,
        public string $campaignId,
        public array $recipientIds,
    ) {}

    public function handle(CampaignCascade $cascade): void
    {
        Tenant::run($this->businessId, fn () => $cascade->continueRows($this->campaignId, $this->recipientIds));
    }
}
