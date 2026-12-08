<?php

namespace App\Events\Domain;

use App\Models\Conversation;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A conversation's assignee/team/bot owner changed.
 * Plain (non-broadcast) domain event; listeners run synchronously with the tenant already set.
 */
class ConversationAssigned
{
    use Dispatchable, SerializesModels;

    public function __construct(public Conversation $conversation) {}
}
