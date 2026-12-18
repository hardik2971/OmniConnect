<?php

namespace App\Services\Inbox;

use App\Models\Business;
use App\Models\CannedResponse;
use App\Models\Conversation;
use App\Models\MediaUpload;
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
            ->first(fn (CannedResponse $r) => $r->appliesTo($conversation->channel) && $this->filter->matchesKeywords($body, ['keywords' => $r->trigger_keywords, 'matchingMethod' => $r->match_type], null));
        if (! $reply || $this->usage->isLimitReached($message->business_id)) {
            return false;
        }
        $text = CannedResponse::render($reply->body, $conversation->contact, Business::query()->whereKey($message->business_id)->value('name'));
        if (! $this->send($conversation, $reply, $text)) {
            return false;
        }
        $reply->increment('usage_count', 1, ['last_used_at' => now()]);
        $this->usage->record($message->business_id);

        return true;
    }

    /**
     * The reply's file goes first, with the text as its caption when it fits; otherwise the text follows on its own.
     * When the file can't be sent the text is still sent, so the customer gets an answer.
     */
    private function send(Conversation $conversation, CannedResponse $reply, string $text): bool
    {
        $media = $reply->media_id ? MediaUpload::query()->find($reply->media_id) : null;
        if ($media && in_array($media->media_type, CannedResponse::MEDIA_TYPES, true)) {
            $caption = $text !== '' && mb_strlen($text) <= CannedResponse::CAPTION_LIMIT ? $text : null;
            $sent = $this->outbound->sendMedia($conversation, $media->media_type, $media, $caption, null, 'bot');
            if ($sent->status !== 'failed') {
                if ($caption === null && $text !== '') {
                    $this->outbound->sendText($conversation, $text, null, 'bot');
                }

                return true; // the file reached the customer
            }
        }

        return $text !== '' && $this->outbound->sendText($conversation, $text, null, 'bot')->status !== 'failed';
    }
}
