<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Base for every realtime event: broadcast on the tenant channel `private-business.{id}`
 * with a plain array payload (already formatted for the UI).
 */
abstract class BusinessBroadcast implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $businessId, public array $payload) {}

    abstract public function broadcastAs(): string;

    public function broadcastOn(): array
    {
        return [new PrivateChannel('business.'.$this->businessId)];
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
