<?php

namespace App\Console\Commands\Inbox;

use App\Jobs\Inbox\PollEmailChannel;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use Illuminate\Console\Command;

/** Queues a read of every connected, switched-on mailbox. */
class PollEmailChannels extends Command
{
    protected $signature = 'email:poll';

    protected $description = 'Read new mail from every connected email channel';

    public function handle(): int
    {
        $n = 0;
        ChannelConnection::withoutGlobalScopes()->where('type', Conversation::EMAIL)->where('status', ChannelConnection::CONNECTED)
            ->where(fn ($q) => $q->whereNull('is_enabled')->orWhere('is_enabled', true))
            ->select(['id', 'business_id'])->orderBy('id')->each(function (ChannelConnection $c) use (&$n) {
                PollEmailChannel::dispatch($c->business_id, $c->id);
                $n++;
            });
        $this->info("Queued $n mailbox(es).");

        return self::SUCCESS;
    }
}
