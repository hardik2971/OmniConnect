<?php

namespace App\Services\Inbox;

use App\Models\Business;
use App\Models\CannedResponse;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Rules\AutomationUsageService;
use App\Services\Rules\RuleFilter;

/**
 * Answers a customer message with the first canned response whose keywords match. It is the last
 * step of the inbound automations: nothing is sent when a person, chatbot, AI agent or rule has the chat.
 */
class CannedAutoReplyService
{
    public function __construct(private RuleFilter $filter, private OutboundMessageService $outbound, private AutomationUsageService $usage) {}

    public function handle(Message $message): bool
    {
        $body = trim((string) $message->text);
        if ($body === '' || $message->type !== 'text') {
            return false;
        }
        $conversation = Conversation::with('contact')->find($message->conversation_id);
        if (! $conversation || $conversation->assignee_id || $conversation->ai_agent_active) {
            return false;
        }
        $reply = CannedResponse::query()->where('is_active', true)->where('auto_reply', true)->orderBy('created_at')->get()
            ->first(fn (CannedResponse $r) => $this->filter->matchesKeywords($body, ['keywords' => $r->trigger_keywords, 'matchingMethod' => $r->match_type], null));
        if (! $reply || $this->usage->isLimitReached($message->business_id)) {
            return false;
        }
        $sent = $this->outbound->sendText($conversation, CannedResponse::render($reply->body, $conversation->contact, Business::query()->whereKey($message->business_id)->value('name')), null, 'bot');
        if ($sent->status === 'failed') {
            return false;
        }
        $reply->increment('usage_count', 1, ['last_used_at' => now()]);
        $this->usage->record($message->business_id);

        return true;
    }
}
