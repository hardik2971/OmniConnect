<?php

namespace App\Events\Realtime;

/** Delivery status/reaction/pin change of a message. Payload: { conversation_id, message_id, status, … }. */
class MessageStatusChanged extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'message.status';
    }
}
