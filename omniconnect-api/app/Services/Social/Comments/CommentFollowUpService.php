<?php

namespace App\Services\Social\Comments;

use App\Models\CommentEvent;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AI\AiAgentService;
use App\Services\Bot\BotEngine;
use Illuminate\Support\Facades\Log;

/**
 * After a Comment to DM private reply, Meta allows nothing more until the person writes back. Their first answer
 * starts the chatbot flow or AI agent the rule names, instead of the usual automations.
 */
class CommentFollowUpService
{
    /** True when this inbound message started a follow-up (the caller then runs no other automation). */
    public function startPending(Message $message): bool
    {
        if (! $message->conversation_id) {
            return false;
        }
        $pending = CommentAutomationService::pendingFollowUps($message->conversation_id);
        if ($pending->isEmpty()) {
            return false;
        }
        // Taken once, even when two messages arrive together.
        if (CommentEvent::whereKey($pending->pluck('id'))->where('follow_up_status', 'pending')->update(['follow_up_status' => 'started']) === 0) {
            return false;
        }
        $event = $pending->first();
        $rule = $event->rule;
        $conversation = Conversation::query()->find($message->conversation_id);
        if (! $rule || ! $conversation) {
            return false;
        }
        try {
            $ok = match ($rule->follow_up) {
                'flow' => $rule->bot_flow_id && app(BotEngine::class)->startSession($conversation, $rule->bot_flow_id, $message),
                'ai_agent' => app(AiAgentService::class)->activateAndReply($conversation, $rule->ai_chatbot_id),
                default => false,
            };
        } catch (\Throwable $e) {
            Log::warning('[comment-dm] follow-up failed', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
            $ok = false;
        }
        if (! $ok) {
            $event->update(['follow_up_status' => 'failed']);
        }

        return $ok;
    }
}
