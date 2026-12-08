<?php

namespace App\Console\Commands\Bot;

use App\Services\Bot\BotEngine;
use Illuminate\Console\Command;

/** Chatbot inactivity timer: sends the exit notice and ends idle bot sessions (per chatbot settings). */
class ProcessChatbotTimers extends Command
{
    protected $signature = 'bot:process-timers';

    protected $description = 'End chatbot sessions idle longer than the configured timer (and send exit notices)';

    public function handle(BotEngine $engine): int
    {
        $count = $engine->processTimers();
        $this->info("Ended {$count} idle bot session(s).");

        return self::SUCCESS;
    }
}
