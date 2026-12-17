<?php

namespace App\Events\Domain;

use App\Models\Message;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A customer message was stored (webhook). Dispatched inside Tenant::run() for the message's business.
 * Plain (non-broadcast) domain event; listeners run synchronously with the tenant already set.
 */
class InboundMessageReceived
{
    use Dispatchable, SerializesModels;

    /** @param  bool  $automate  false when the message came in on a switched-off channel: stored, but no bot, rule or AI answers */
    public function __construct(public Message $message, public bool $automate = true) {}
}
