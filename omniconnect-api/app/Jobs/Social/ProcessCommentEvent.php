<?php

namespace App\Jobs\Social;

use App\Models\ChannelConnection;
use App\Services\Social\Comments\CommentAutomationService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One comment on a Facebook Page or Instagram post, from Meta's checked webhook. */
class ProcessCommentEvent implements ShouldQueue
{
    use Queueable;

    // Not tried again: a reply that reached Meta must not be sent twice.
    public int $tries = 1;

    public int $timeout = 85;

    /** @param  array  $comment  see CommentAutomationService::comment() */
    public function __construct(public string $businessId, public string $connectionId, public array $comment) {}

    public function handle(CommentAutomationService $automation): void
    {
        Tenant::run($this->businessId, function () use ($automation) {
            $c = ChannelConnection::query()->find($this->connectionId);
            if ($c?->status === ChannelConnection::CONNECTED) {
                $automation->handle($c, $this->comment);
            }
        });
    }
}
