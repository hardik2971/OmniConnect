<?php

namespace App\Jobs\Inbox;

use App\Models\ChannelConnection;
use App\Services\Channels\ChannelInboundService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One delivery from Telegram, Twilio or Meta, already checked to be real. */
class ProcessChannelEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 85;

    public array $backoff = [10, 60];

    public function __construct(public string $businessId, public string $connectionId, public array $payload) {}

    public function handle(ChannelInboundService $inbound): void
    {
        Tenant::run($this->businessId, function () use ($inbound) {
            $c = ChannelConnection::query()->find($this->connectionId);
            if ($c?->status === ChannelConnection::CONNECTED) {
                $inbound->handle($c, $this->payload);
            }
        });
    }
}
