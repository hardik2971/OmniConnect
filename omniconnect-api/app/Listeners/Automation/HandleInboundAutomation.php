<?php

namespace App\Listeners\Automation;

use App\Events\Domain\InboundMessageReceived;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AI\AiAgentService;
use App\Services\Bot\BotEngine;
use App\Services\Inbox\CannedAutoReplyService;
use App\Services\Rules\CustomerUnresponsiveService;
use App\Services\Rules\RuleEngine;
use App\Services\Shopify\ShopifyCodService;
use App\Services\Social\Comments\CommentFollowUpService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

/**
 * The inbound automation orchestrator (reference: webhook.service runInboundMessageAutomation):
 *   1. cancel pending customer-unresponsive follow-ups (the customer replied);
 *   2. start-chatbot rules (a keyword may switch flows even mid-session);
 *   3. otherwise: the bot continues/starts a session; if no bot handled it, the AI agent
 *      (when AI mode is on); if the AI didn't own the message, every other rule runs;
 *   4. a canned response with automatic replies answers when none of the above wrote anything.
 */
class HandleInboundAutomation implements ShouldQueue
{
    /** Message types that never feed automations (reactions, system sentinels, orders). */
    private const SKIPPED_TYPES = ['reaction', 'system', 'order', 'unsupported'];

    public function handle(InboundMessageReceived $event): void
    {
        $message = $event->message;
        if ($message->direction !== 'inbound' || ! $message->business_id) {
            return;
        }

        Tenant::run($message->business_id, function () use ($message, $event) {
            $conversation = Conversation::query()->find($message->conversation_id);
            if (! $conversation) {
                return;
            }

            app(CustomerUnresponsiveService::class)->cancelOnCustomerReply($conversation, $message->created_at ?? now());

            if (! $event->automate || in_array($message->type, self::SKIPPED_TYPES, true) || $this->isClaimedByCommerce($message)) {
                return;
            }

            $this->run($message);
        });
    }

    /**
     * A Shopify COD Confirm/Cancel tap is handled by its own listener; like the reference,
     * no chatbot/rule may also respond to the button text.
     */
    private function isClaimedByCommerce(Message $message): bool
    {
        $cod = ShopifyCodService::class;

        return class_exists($cod) && method_exists($cod, 'extractPayload') && $cod::extractPayload($message) !== null;
    }

    private function run(Message $message): void
    {
        $rules = app(RuleEngine::class);

        // The first answer to a Comment to DM private reply starts the flow or AI agent its rule names.
        try {
            if (app(CommentFollowUpService::class)->startPending($message)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::error('[inbound-automation] comment follow-up failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }

        try {
            if ($rules->runStartChatbotRulesForInbound($message)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::error('[inbound-automation] start-chatbot rules failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }

        $botContinued = false;
        try {
            $botContinued = (bool) app(BotEngine::class)->handleInbound($message);
        } catch (\Throwable $e) {
            Log::error('[inbound-automation] bot engine failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }

        // With no chatbot owning the message, an active AI agent answers it (or hands off)
        // and the rule pipeline is skipped so it can't double-reply.
        $aiHandled = false;
        if (! $botContinued) {
            try {
                $aiHandled = app(AiAgentService::class)->handleInbound($message);
            } catch (\Throwable $e) {
                Log::error('[inbound-automation] AI agent failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
            }
        }

        if (! $aiHandled) {
            $written = fn () => Message::query()->where('conversation_id', $message->conversation_id)->where('direction', 'outbound')->where('type', '<>', 'system')->count();
            $before = $written();
            // Non-chatbot rules always run (even with a live bot session) so media-type
            // and other rules still fire.
            $rules->runRulesForInbound($message);

            if (! $botContinued && $written() === $before) {
                try {
                    app(CannedAutoReplyService::class)->handle($message);
                } catch (\Throwable $e) {
                    Log::error('[inbound-automation] automatic canned reply failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
                }
            }
        }
    }
}
