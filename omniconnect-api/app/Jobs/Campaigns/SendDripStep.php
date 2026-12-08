<?php

namespace App\Jobs\Campaigns;

use App\Services\Campaigns\DripCampaignService;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Sends one drip step to one recipient (dispatched delayed until the step's send time). */
class SendDripStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public string $businessId,
        public string $campaignId,
        public string $dripRecipientId,
        public string $dripMessageId,
    ) {}

    public function handle(DripCampaignService $drips): void
    {
        Tenant::run($this->businessId, fn () => $drips->processStepSend($this->campaignId, $this->dripRecipientId, $this->dripMessageId));
    }
}
