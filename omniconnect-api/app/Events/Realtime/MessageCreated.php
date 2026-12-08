<?php

namespace App\Events\Realtime;

/** A message was stored in a conversation (inbound, outbound or system). Payload: { conversation_id, message }. */
class MessageCreated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'message.created';
    }
}
