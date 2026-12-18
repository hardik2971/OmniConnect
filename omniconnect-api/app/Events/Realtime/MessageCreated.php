<?php

namespace App\Events\Realtime;

/**
 * A message was stored in a conversation (inbound, outbound or system) or a group. Built from { conversation_id | group_id,
 * message }, but only ids go out: the tenant channel reaches every member, including teammates limited to other channels,
 * so the app refetches the thread (which applies channel access) instead of reading the message text from here.
 */
class MessageCreated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'message.created';
    }

    public function broadcastWith(): array
    {
        return array_filter([
            'conversation_id' => $this->payload['conversation_id'] ?? null,
            'group_id' => $this->payload['group_id'] ?? null,
            'message_id' => $this->payload['message']['id'] ?? $this->payload['message_id'] ?? null,
        ], fn ($v) => $v !== null);
    }
}
