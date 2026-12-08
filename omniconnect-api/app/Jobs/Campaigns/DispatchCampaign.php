<?php

namespace App\Jobs\Campaigns;

use App\Services\Campaigns\CampaignDispatcher;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Claims a broadcast campaign's pending recipients and fans them out as delayed 70-recipient chunk jobs. */
class DispatchCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public string $businessId, public string $campaignId) {}

    public function handle(CampaignDispatcher $dispatcher): void
    {
        Tenant::run($this->businessId, fn () => $dispatcher->prepareDispatch($this->campaignId));
    }
}
