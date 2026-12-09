<?php

namespace App\Listeners\Inbox;

use App\Events\Domain\InboundMessageReceived;
use App\Models\Conversation;
use App\Services\Settings\InboxSettingsService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/** Applies Settings › Inbox & chatbot › automatic assignment when a customer writes into an unassigned chat. */
class AutoAssignInboundConversation
{
    public function __construct(private InboxSettingsService $settings) {}

    public function handle(InboundMessageReceived $event): void
    {
        $message = $event->message;
        if ($message->direction !== 'inbound' || ! $message->business_id || ! $message->conversation_id) {
            return;
        }

        try {
            Tenant::run($message->business_id, function () use ($message) {
                $conversation = Conversation::query()->find($message->conversation_id);
                if ($conversation) {
                    $this->settings->autoAssign($conversation);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Auto-assignment skipped', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }
    }
}
