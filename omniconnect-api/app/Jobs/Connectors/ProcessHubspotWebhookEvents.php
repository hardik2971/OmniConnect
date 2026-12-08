<?php

namespace App\Jobs\Connectors;

use App\Services\Connectors\HubspotWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Processes a verified HubSpot webhook batch after the receiver has acked 200. */
class ProcessHubspotWebhookEvents implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public array $events) {}

    public function handle(HubspotWebhookService $service): void
    {
        $service->processEvents($this->events);
    }
}
