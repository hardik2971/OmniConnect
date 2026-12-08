<?php

namespace App\Jobs\Campaigns;

use App\Services\Campaigns\CampaignDispatcher;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one chunk (≤ 70 recipients — one second of Meta throughput). Chunk N is dispatched with an
 * N-second delay so a campaign stays under 80 msg/s. Only rows still `queued` are sent, so a retry
 * or redelivery never double-sends.
 */
class SendCampaignChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    /** @param string[] $recipientIds campaign_contacts ids */
    public function __construct(
        public string $businessId,
        public string $campaignId,
        public array $recipientIds,
        public int $chunkIndex = 0,
        public int $chunkCount = 1,
    ) {}

    public function handle(CampaignDispatcher $dispatcher): void
    {
        Tenant::run($this->businessId, fn () => $dispatcher->sendChunk($this->campaignId, $this->recipientIds));
    }
}
