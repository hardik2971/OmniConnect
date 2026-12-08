<?php

namespace App\Jobs\Connectors;

use App\Services\Connectors\HubspotSyncService;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Mirrors one local contact change to HubSpot (upsert, or archive when $archiveHubspotId is set). */
class SyncHubspotContact implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public array $backoff = [60];

    public function __construct(public string $businessId, public ?string $contactId, public ?string $archiveHubspotId = null) {}

    public function handle(HubspotSyncService $sync): void
    {
        Tenant::run($this->businessId, function () use ($sync) {
            if ($this->archiveHubspotId) {
                $sync->archiveInHubspot($this->archiveHubspotId);
            } elseif ($this->contactId) {
                $sync->exportContact($this->contactId);
            }
        });
    }
}
