<?php

namespace App\Console\Commands\Inbox;

use App\Events\Realtime\ConversationUpdated;
use App\Models\Conversation;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Flips conversations whose 24h customer-service window has closed to is_expired=true and tells open inboxes,
 * so the composer switches to "send a template" without a page reload.
 */
class ExpireConversationWindows extends Command
{
    protected $signature = 'inbox:expire-windows {--chunk=500}';

    protected $description = 'Mark conversations whose 24-hour WhatsApp window has closed as expired';

    public function handle(): int
    {
        $count = 0;
        Conversation::withoutGlobalScopes()
            ->where('is_expired', false)->whereIn('channel', Conversation::WINDOW_CHANNELS)
            ->whereNotNull('window_expires_at')
            ->where('window_expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById((int) $this->option('chunk'), function ($rows) use (&$count) {
                foreach ($rows as $c) {
                    Tenant::run($c->business_id, function () use ($c) {
                        $c->forceFill(['is_expired' => true, 'expired_at' => $c->window_expires_at ?? now()])->saveQuietly();
                        Realtime::emit(new ConversationUpdated($c->business_id, [
                            'id' => $c->id,
                            'is_expired' => true,
                            'window_state' => 'expired',
                            'expired_at' => $c->window_expires_at?->toIso8601String(),
                        ]));
                    });
                    $count++;
                }
            });

        $this->info("Expired {$count} conversation window(s).");

        return self::SUCCESS;
    }
}
