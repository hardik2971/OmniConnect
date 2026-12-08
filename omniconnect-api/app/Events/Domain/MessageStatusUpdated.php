<?php

namespace App\Events\Domain;

use App\Models\Message;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An outbound message changed delivery status (sent|delivered|read|failed) from a Meta status webhook.
 * Plain (non-broadcast) domain event; listeners run synchronously with the tenant already set.
 */
class MessageStatusUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(public Message $message, public string $status) {}
}
