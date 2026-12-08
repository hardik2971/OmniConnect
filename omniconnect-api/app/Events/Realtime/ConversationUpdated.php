<?php

namespace App\Events\Realtime;

/** Conversation row changed (preview, unread, assignment, window). Payload: formatted conversation (partial allowed, always has id). */
class ConversationUpdated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }
}
