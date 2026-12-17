<?php

namespace App\Jobs\Inbox;

use App\Models\ChannelConnection;
use App\Services\Email\EmailInboxService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads new mail of one connected mailbox. One at a time per mailbox. */
class PollEmailChannel implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 170;

    public int $uniqueFor = 600;

    public function __construct(public string $businessId, public string $connectionId) {}

    public function uniqueId(): string
    {
        return $this->connectionId;
    }

    public function handle(EmailInboxService $inbox): void
    {
        Tenant::run($this->businessId, function () use ($inbox) {
            $c = ChannelConnection::query()->find($this->connectionId);
            if ($c) {
                $inbox->poll($c);
            }
        });
    }
}
