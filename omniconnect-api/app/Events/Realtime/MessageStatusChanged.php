<?php

namespace App\Events\Realtime;

/**
 * Delivery status/reaction/pin change of a message. Built from { conversation_id | group_id, message_id, status, … }; the
 * formatted message and reactions some callers add stay off the tenant channel (it reaches teammates limited to other
 * channels). Without a status the app refetches the thread.
 */
class MessageStatusChanged extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'message.status';
    }

    public function broadcastWith(): array
    {
        return array_intersect_key($this->payload, array_flip(['conversation_id', 'group_id', 'message_id', 'status']));
    }
}
