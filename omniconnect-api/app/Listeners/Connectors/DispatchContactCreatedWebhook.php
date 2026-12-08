<?php

namespace App\Listeners\Connectors;

use App\Events\Domain\ContactCreated;
use App\Services\Connectors\ConnectorWebhookDispatcher;
use App\Services\Connectors\ConnectorWebhookEvents as E;
use Illuminate\Contracts\Queue\ShouldQueue;

class DispatchContactCreatedWebhook implements ShouldQueue
{
    public function __construct(private ConnectorWebhookDispatcher $dispatcher) {}

    public function handle(ContactCreated $event): void
    {
        $c = $event->contact;
        $this->dispatcher->dispatch($c->business_id, E::CONTACT_CREATED, [
            'event' => E::CONTACT_CREATED,
            'timestamp' => now()->toIso8601String(),
            'data' => [
                'contact_id' => $c->id,
                'name' => $c->name,
                'phone' => $c->wa_id,
                'country_code' => $c->country_code,
                'source' => $c->source,
            ],
        ]);
    }
}
