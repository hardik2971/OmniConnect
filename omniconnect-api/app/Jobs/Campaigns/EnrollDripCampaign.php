<?php

namespace App\Jobs\Campaigns;

use App\Services\Campaigns\DripCampaignService;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Enrolls a drip campaign's audience and queues each journey's first step. */
class EnrollDripCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public string $businessId, public string $campaignId) {}

    public function handle(DripCampaignService $drips): void
    {
        Tenant::run($this->businessId, fn () => $drips->processEnroll($this->campaignId));
    }
}
