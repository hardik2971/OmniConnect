<?php

namespace App\Console\Commands\Inbox;

use App\Models\AiChatbotLog;
use Illuminate\Console\Command;

class PruneAiLogs extends Command
{
    protected $signature = 'ai:prune-logs {--days=90}';

    protected $description = 'Delete old AI agent history';

    public function handle(): int
    {
        $before = now()->subDays(max(1, (int) $this->option('days')));
        $deleted = 0;
        do {
            $ids = AiChatbotLog::query()->where('created_at', '<', $before)->limit(1000)->pluck('id');
            $deleted += AiChatbotLog::query()->whereIn('id', $ids)->delete();
        } while ($ids->isNotEmpty());
        $this->info("Deleted {$deleted} rows.");

        return self::SUCCESS;
    }
}
