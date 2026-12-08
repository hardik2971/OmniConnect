<?php

namespace App\Console\Commands\Bot;

use App\Services\Bot\BotEngine;
use Illuminate\Console\Command;

/** Resumes bot sessions whose Time Delay has elapsed (backstop for ResumeBotDelayJob). */
class ProcessBotDelays extends Command
{
    protected $signature = 'bot:process-delays {--limit=200}';

    protected $description = 'Resume chatbot sessions paused on a Time Delay node that are now due';

    public function handle(BotEngine $engine): int
    {
        $count = $engine->processDueDelays((int) $this->option('limit'));
        $this->info("Resumed {$count} bot session(s).");

        return self::SUCCESS;
    }
}
