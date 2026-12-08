<?php

namespace App\Listeners\Campaigns;

use App\Events\Domain\InboundMessageReceived;
use App\Models\Conversation;
use App\Services\Campaigns\DripCampaignService;
use App\Services\Sequences\SequenceEngine;
use App\Support\Tenant;

/**
 * A customer reply stops that contact's active drip journeys and sequences whose stop_on_reply
 * is enabled (reference webhook.service). Replied counters are computed on read.
 */
class StopJourneysOnCustomerReply
{
    public function __construct(private DripCampaignService $drips, private SequenceEngine $sequences) {}

    public function handle(InboundMessageReceived $event): void
    {
        $message = $event->message;
        if ($message->direction !== 'inbound') {
            return;
        }
        Tenant::run($message->business_id, function () use ($message) {
            $contactId = Conversation::query()->whereKey($message->conversation_id)->value('contact_id');
            if (! $contactId) {
                return;
            }
            $this->drips->stopOnCustomerReply($contactId);
            $this->sequences->stopOnCustomerReply($contactId);
        });
    }
}
