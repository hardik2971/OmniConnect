<?php

namespace App\Events\Realtime;

/**
 * Conversation row changed (preview, unread, assignment, window). Built from the formatted conversation (partial allowed,
 * always has id), but only the id goes out: the tenant channel reaches every member, including teammates limited to
 * other channels, so the app refetches the chat list (which applies channel access) instead of reading the row from here.
 */
class ConversationUpdated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->payload['id'] ?? null];
    }
}
