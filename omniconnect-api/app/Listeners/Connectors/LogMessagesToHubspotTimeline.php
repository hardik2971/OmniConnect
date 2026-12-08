<?php

namespace App\Listeners\Connectors;

use App\Events\Domain\InboundMessageReceived;
use App\Events\Domain\MessageStatusUpdated;
use App\Services\Connectors\HubspotTimelineService;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Logs inbound messages and sent outbound messages on the linked HubSpot contact's timeline. */
class LogMessagesToHubspotTimeline implements ShouldQueue
{
    public function __construct(private HubspotTimelineService $timeline) {}

    public function handle(InboundMessageReceived $event): void
    {
        $this->timeline->log($event->message);
    }

    public function handleStatus(MessageStatusUpdated $event): void
    {
        if ($event->message->direction === 'outbound' && strtolower($event->status) === 'sent') {
            $this->timeline->log($event->message);
        }
    }
}
