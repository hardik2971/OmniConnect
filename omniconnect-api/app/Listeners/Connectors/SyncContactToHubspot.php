<?php

namespace App\Listeners\Connectors;

use App\Events\Domain\ContactCreated;
use App\Services\Connectors\HubspotSyncService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;

/** New local contact → mirror to HubSpot when connected (contacts imported FROM HubSpot are skipped). */
class SyncContactToHubspot implements ShouldQueue
{
    public function __construct(private HubspotSyncService $sync) {}

    public function handle(ContactCreated $event): void
    {
        $contact = $event->contact;
        if ($contact->source === HubspotSyncService::CONTACT_SOURCE) {
            return;
        }
        Tenant::run($contact->business_id, fn () => $this->sync->exportContact($contact->id));
    }
}
