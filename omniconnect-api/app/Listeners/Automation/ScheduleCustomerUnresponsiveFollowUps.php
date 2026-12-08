<?php

namespace App\Listeners\Automation;

use App\Events\Domain\MessageStatusUpdated;
use App\Services\Rules\CustomerUnresponsiveService;

/**
 * Starts "customer is unresponsive" timers for an outgoing AGENT message (sender_type user)
 * once Meta accepted it. Deduped per (rule, message), so later delivered/read updates are no-ops.
 * Core can also call CustomerUnresponsiveService::scheduleForOutgoingMessage() right after a send.
 */
class ScheduleCustomerUnresponsiveFollowUps
{
    public function handle(MessageStatusUpdated $event): void
    {
        $message = $event->message;
        if ($message->direction !== 'outbound' || $message->sender_type !== 'user') {
            return;
        }
        if (! in_array($event->status, ['sent', 'delivered', 'read'], true)) {
            return;
        }

        app(CustomerUnresponsiveService::class)->scheduleForOutgoingMessage($message);
    }
}
