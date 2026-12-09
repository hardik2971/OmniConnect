<?php

namespace App\Console\Commands\Inbox;

use App\Services\Settings\InboxSettingsService;
use Illuminate\Console\Command;

/** Solves open/pending chats that have been silent longer than each business's auto-solve window. */
class AutoResolveConversations extends Command
{
    protected $signature = 'inbox:auto-resolve';

    protected $description = 'Solve conversations idle longer than the business auto-solve setting';

    public function handle(InboxSettingsService $settings): int
    {
        $this->info('Solved '.$settings->autoResolveDue().' conversation(s).');

        return self::SUCCESS;
    }
}
