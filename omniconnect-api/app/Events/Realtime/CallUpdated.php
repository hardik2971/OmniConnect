<?php

namespace App\Events\Realtime;

/** A call row changed (ringing, answered, ended…). Payload: formatted call (+ sdp when present). */
class CallUpdated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'call.updated';
    }
}
