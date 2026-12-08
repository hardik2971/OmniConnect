<?php

namespace App\Jobs\Bot;

use App\Services\Bot\BotEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Resumes a bot session parked on a Time Delay node. Dispatched with the node's delay;
 * `bot:process-delays` is the durable backstop. Idempotent (atomic WAITING → ACTIVE claim).
 */
class ResumeBotDelayJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public string $sessionId) {}

    public function handle(BotEngine $engine): void
    {
        // BotEngine::resumeDelaySession resolves the session's business and runs inside Tenant::run().
        $engine->resumeDelaySession($this->sessionId);
    }
}
