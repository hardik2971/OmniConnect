<?php

namespace App\Events\Realtime;

/** An agent is typing in a conversation. Payload: { conversation_id, user_id, user_name }. */
class Typing extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'typing';
    }
}
