<?php

namespace App\Services\Bot;

use App\Events\Domain\ConversationAssigned;
use App\Jobs\Bot\ResumeBotDelayJob;
use App\Models\BotEdge;
use App\Models\BotFlow;
use App\Models\BotFlowRun;
use App\Models\BotNode;
use App\Models\Business;
use App\Models\ChatbotSettings;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationBotSession;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Models\Team;
use App\Services\AI\AiAgentService;
use App\Services\Commerce\ProductSearch;
use App\Services\Crm\PipelineService;
use App\Services\Inbox\ConversationService;
use App\Services\Notifications\NotificationService;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Chatbot runtime: walks a BotFlow graph for a conversation. One ConversationBotSession per
 * conversation holds the current node + collected variables. Nodes that wait for the customer
 * (message with buttons, question, WhatsApp Flow) stop the walk; the next inbound message
 * continues it (handleInbound). Time Delay / Collect Payment park the session as `waiting`.
 *
 * The inbound orchestrator (B2) calls handleInbound(); this class never listens to events itself.
 */
class BotEngine
{
    public const VIEW_MORE_DATES = 'View more dates';

    private const DATE_PAGE_SIZE = 5;

    /** Safety net against cycles of non-waiting nodes within one walk. */
    public const MAX_HOPS = 200;

    private const PAYMENT_REMINDER_COOLDOWN_SECONDS = 120;

    private const PAYMENT_MAX_REMINDERS = 3;

    /** A default flow restarts for a returning customer only after this long since the last session. */
    private const DEFAULT_FLOW_COOLDOWN_HOURS = 24;

    private const MONTHS = ['jan' => '01', 'feb' => '02', 'mar' => '03', 'apr' => '04', 'may' => '05', 'jun' => '06',
        'jul' => '07', 'aug' => '08', 'sep' => '09', 'oct' => '10', 'nov' => '11', 'dec' => '12'];

    private int $hops = 0;

    public function __construct(
        private BotMessageService $messages,
        private ChatbotSettingsService $settings,
    ) {}

    // =====================================================================================
    // Public interface
    // =====================================================================================

    /**
     * Handle a customer's inbound message: continue the live session, or start a keyword-matched
     * (or default) flow. Returns true when the bot consumed the message.
     */
    public function handleInbound(Message $message): bool
    {
        if ($message->direction !== 'inbound' || ! $message->business_id) {
            return false;
        }

        return Tenant::run($message->business_id, function () use ($message) {
            $this->hops = 0;
            $conversation = Conversation::find($message->conversation_id);
            if (! $conversation) {
                return false;
            }
            $in = $this->parseInbound($message);

            if ($in['flow_response'] !== null) {
                return $this->resumeFlowSubmission($conversation, $in['flow_response']);
            }

            $session = ConversationBotSession::where('conversation_id', $conversation->id)->first();

            // A flow waiting on a payment owns the chat: remind, keep waiting.
            if ($session?->status === ConversationBotSession::WAITING
                && ($session->pending_payment_request_id || $session->pending_creem_payment_request_id)) {
                $this->remindPendingPayment($session, $conversation);

                return true;
            }

            $waitingNode = $session?->status === ConversationBotSession::WAITING && $session->current_node_id ? BotNode::find($session->current_node_id) : null;
            $waitsForReply = $waitingNode?->node_type === 'wait_reply';

            // A typed keyword may switch flows even mid-session (a button/list tap never does).
            $keywordFlow = $in['is_interactive'] ? null
                : $this->matchKeywordFlow($in['body'], $waitsForReply || $session?->status === ConversationBotSession::ACTIVE);
            if ($keywordFlow && ! $conversation->assignee_id) {
                if ($session && $session->isLive()) {
                    $this->recordEnded($conversation, $session->flow_id);
                }

                return $this->startSession($conversation, $keywordFlow->id, $message);
            }

            if ($session && $session->status === ConversationBotSession::ACTIVE) {
                $this->continueSession($session, $conversation, $in['body'], $in['is_interactive'], $in['reply_id']);

                return true;
            }

            if ($waitsForReply) {
                return $this->resumeWithReply($session, $waitingNode, $conversation, $in['body']);
            }

            if ($session && $session->status === ConversationBotSession::WAITING) {
                return false; // paused on a Time Delay: the message goes to the inbox / other automations
            }

            $flowId = $this->flowForMessage($conversation, $session);

            return $flowId !== null && $this->startSession($conversation, $flowId, $message);
        });
    }

    /**
     * The flow an ordinary message starts in a chat nobody owns: one for new customers, then one for any
     * message, then the default flow (the last two at most once per cooldown window).
     */
    private function flowForMessage(Conversation $conversation, ?ConversationBotSession $session): ?string
    {
        if ($conversation->assignee_id || $conversation->ai_agent_active) {
            return null;
        }
        $triggered = BotFlow::where('is_active', true)->whereIn('trigger_type', ['first_message', 'any_message'])->orderBy('created_at')->get(['id', 'trigger_type']);
        $first = $triggered->firstWhere('trigger_type', 'first_message');
        if ($first && ! $session && Message::where('conversation_id', $conversation->id)->where('direction', 'inbound')->limit(2)->count() <= 1) {
            return $first->id;
        }
        if ($session && ! $session->updated_at?->lt(now()->subHours(self::DEFAULT_FLOW_COOLDOWN_HOURS))) {
            return null;
        }
        if ($any = $triggered->firstWhere('trigger_type', 'any_message')) {
            return $any->id;
        }
        $default = $this->settings->get($conversation->business_id)['default_flow_id'] ?? null;

        return $default && BotFlow::whereKey($default)->where('is_active', true)->exists() ? $default : null;
    }

    /** The reply a Wait for reply step was waiting for. False when its time ran out at the same moment. */
    private function resumeWithReply(ConversationBotSession $session, BotNode $node, Conversation $conversation, string $reply): bool
    {
        $claimed = ConversationBotSession::whereKey($session->id)->where('status', ConversationBotSession::WAITING)->where('current_node_id', $node->id)
            ->update(['status' => ConversationBotSession::ACTIVE, 'resume_at' => null, 'last_user_message_at' => now()]);
        if ($claimed === 0) {
            return false;
        }
        $key = trim((string) $node->save_variable);
        if ($key !== '') {
            $this->saveAnswer($session, $conversation, $key, $reply);
        }
        $this->advanceToBranch($session->id, $this->edgesFrom($node->id), 'replied', $conversation);

        return true;
    }

    /**
     * Start the live flow made for abandoned carts. False when there is none, someone already handles the
     * chat, or its first message could not be sent: the caller then sends its usual recovery template.
     *
     * @param  array<string, string>  $variables  customer_name, recovery_url, order_total, currency
     */
    public function startForAbandonedCheckout(Contact $contact, array $variables): bool
    {
        return Tenant::run($contact->business_id, function () use ($contact, $variables) {
            $flow = BotFlow::where('is_active', true)->where('trigger_type', 'checkout_abandoned')->orderBy('created_at')->first();
            if (! $flow) {
                return false;
            }
            $conversation = app(ConversationService::class)->findOrCreateForContact($contact);
            if ($conversation->assignee_id || $this->hasActiveSession($conversation) || ! $this->startSession($conversation, $flow->id, null, $variables)) {
                return false;
            }

            return ConversationBotSession::where('conversation_id', $conversation->id)->value('status') !== ConversationBotSession::ERROR;
        });
    }

    /**
     * Start (or restart) a flow for a conversation. False when the flow is missing or has no nodes.
     *
     * @param  array<string, string>  $variables  known before the first step runs
     */
    public function startSession(Conversation $conversation, string $flowId, ?Message $trigger = null, array $variables = []): bool
    {
        return Tenant::run($conversation->business_id, function () use ($conversation, $flowId, $variables) {
            $flow = BotFlow::find($flowId);
            // A voice flow answers phone calls; it never runs on a chat.
            if (! $flow || $flow->isVoice()) {
                return false;
            }
            $startNode = BotNode::where('flow_id', $flowId)->where('is_start_node', true)->first()
                ?? BotNode::where('flow_id', $flowId)->orderBy('created_at')->first();
            if (! $startNode) {
                Log::warning('[bot.engine] no nodes found for flow', ['flow_id' => $flowId]);

                return false;
            }

            $now = now();
            $attributes = [
                'flow_id' => $flowId, 'current_node_id' => $startNode->id, 'variables' => $variables,
                'status' => ConversationBotSession::ACTIVE, 'resume_at' => null, 'pending_flow_token' => null,
                'pending_payment_request_id' => null, 'pending_creem_payment_request_id' => null,
                'step_count' => 0, 'fallback_count' => 0, 'exit_notice_sent' => false,
                'completed_at' => null, 'handed_off_at' => null, 'last_user_message_at' => $now, 'started_at' => $now,
            ];
            $session = ConversationBotSession::where('conversation_id', $conversation->id)->first();
            if ($session) {
                $session->fill($attributes)->save();
            } else {
                $session = ConversationBotSession::create(['conversation_id' => $conversation->id] + $attributes);
            }

            $this->closeRuns($conversation, BotFlowRun::REPLACED);
            BotFlowRun::create(['flow_id' => $flowId, 'conversation_id' => $conversation->id, 'status' => BotFlowRun::RUNNING, 'started_at' => $now]);
            $this->setBotActive($conversation, true);
            $this->messages->recordActivity($conversation, ['event' => 'started', 'bot' => $flow->name, 'rule' => null]);
            $this->hops = 0;
            $this->executeNode($session->id, $startNode, $conversation);

            return true;
        });
    }

    /** Close the live (active/waiting) session. $reason: ended|completed|handed_off|expired|error. */
    public function endActiveSession(Conversation $conversation, string $reason = 'ended'): void
    {
        Tenant::run($conversation->business_id, function () use ($conversation, $reason) {
            $status = match ($reason) {
                'handed_off', 'handoff' => ConversationBotSession::HANDED_OFF,
                'expired' => ConversationBotSession::EXPIRED,
                'error' => ConversationBotSession::ERROR,
                default => ConversationBotSession::COMPLETED,
            };
            $session = ConversationBotSession::where('conversation_id', $conversation->id)
                ->whereIn('status', [ConversationBotSession::ACTIVE, ConversationBotSession::WAITING])->first();
            if ($session) {
                $session->forceFill(['status' => $status, 'resume_at' => null]
                    + ($status === ConversationBotSession::HANDED_OFF ? ['handed_off_at' => now()] : ['completed_at' => now()]))->save();
                $this->recordEnded($conversation, $session->flow_id);
            }
            $this->setBotActive($conversation, false);
        });
    }

    public function hasActiveSession(Conversation $conversation): bool
    {
        return Tenant::run($conversation->business_id, fn () => ConversationBotSession::where('conversation_id', $conversation->id)
            ->whereIn('status', [ConversationBotSession::ACTIVE, ConversationBotSession::WAITING])->exists());
    }

    // =====================================================================================
    // Resume entry points (jobs, schedulers, payment webhooks)
    // =====================================================================================

    /** Resume a session parked on a Time Delay node once due. Atomic claim: only one caller advances. */
    public function resumeDelaySession(string $sessionId): bool
    {
        $row = ConversationBotSession::withoutGlobalScope('business')->find($sessionId);
        if (! $row) {
            return false;
        }

        return Tenant::run($row->business_id, function () use ($sessionId) {
            $claimed = ConversationBotSession::whereKey($sessionId)
                ->where('status', ConversationBotSession::WAITING)
                ->whereNull('pending_payment_request_id')->whereNull('pending_creem_payment_request_id')
                ->whereNotNull('resume_at')->where('resume_at', '<=', now())
                ->update(['status' => ConversationBotSession::ACTIVE, 'resume_at' => null, 'last_user_message_at' => now()]);
            if ($claimed === 0) {
                return false;
            }
            $session = ConversationBotSession::find($sessionId);
            $node = $session?->current_node_id ? BotNode::find($session->current_node_id) : null;
            $conversation = $session ? Conversation::find($session->conversation_id) : null;
            if (! $node || ! $conversation) {
                return false;
            }
            $this->hops = 0;
            $node->node_type === 'wait_reply'
                ? $this->advanceToBranch($session->id, $this->edgesFrom($node->id), 'timeout', $conversation)
                : $this->advanceToNext($session, $node, $conversation);

            return true;
        });
    }

    /** Scheduler backstop for delayed sessions. Returns how many were resumed. */
    public function processDueDelays(int $limit = 200): int
    {
        $ids = ConversationBotSession::withoutGlobalScope('business')
            ->where('status', ConversationBotSession::WAITING)
            ->whereNotNull('resume_at')->where('resume_at', '<=', now())
            ->orderBy('resume_at')->limit($limit)->pluck('id');

        $resumed = 0;
        foreach ($ids as $id) {
            try {
                $resumed += $this->resumeDelaySession($id) ? 1 : 0;
            } catch (\Throwable $e) {
                Log::warning('[bot-delay] resume failed', ['session_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $resumed;
    }

    /**
     * Chatbot inactivity timer: end sessions idle for `timer_minutes`, warning the customer
     * `exit_notification_minutes_before` earlier. Returns how many sessions were ended.
     */
    public function processTimers(): int
    {
        $ended = 0;
        $rows = ChatbotSettings::withoutGlobalScope('business')->where('timer_minutes', '>', 0)->get();
        foreach ($rows as $settings) {
            $ended += (int) Tenant::run($settings->business_id, function () use ($settings) {
                $count = 0;
                $timeout = $settings->timer_minutes * 60;
                $noticeBefore = max(0, (int) $settings->exit_notification_minutes_before) * 60;
                $sessions = ConversationBotSession::where('status', ConversationBotSession::ACTIVE)->limit(500)->get();
                foreach ($sessions as $session) {
                    try {
                        $baseline = $session->last_user_message_at ?? $session->started_at ?? $session->created_at;
                        $inactive = $baseline ? now()->getTimestamp() - $baseline->getTimestamp() : 0;
                        $conversation = Conversation::find($session->conversation_id);
                        if (! $conversation) {
                            continue;
                        }
                        if ($inactive >= $timeout) {
                            $session->forceFill(['status' => ConversationBotSession::COMPLETED, 'completed_at' => now(), 'exit_notice_sent' => false])->save();
                            $this->setBotActive($conversation, false);
                            $this->recordEnded($conversation, $session->flow_id);
                            $count++;
                        } elseif ($settings->exit_notification_enabled && trim((string) $settings->exit_notification_message) !== ''
                            && ! $session->exit_notice_sent && $inactive >= $timeout - $noticeBefore) {
                            $this->messages->sendText($conversation, (string) $settings->exit_notification_message);
                            $session->forceFill(['exit_notice_sent' => true])->save();
                        }
                    } catch (\Throwable $e) {
                        Log::warning('[chatbot-timer] session tick failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
                    }
                }

                return $count;
            });
        }

        return $ended;
    }

    /**
     * Resume a session paused on a WhatsApp Flow node with the form submission (nfm_reply).
     * Answer keys merge into the session variables (also prefixed with the flow's slug).
     */
    public function resumeFlowSubmission(Conversation $conversation, string $responseJson): bool
    {
        return Tenant::run($conversation->business_id, function () use ($conversation, $responseJson) {
            $session = ConversationBotSession::where('conversation_id', $conversation->id)->first();
            if (! $session || $session->status !== ConversationBotSession::ACTIVE) {
                return false;
            }
            $node = $session->current_node_id ? BotNode::find($session->current_node_id) : null;
            if (! $node || $node->node_type !== 'whatsapp_flow') {
                return false;
            }

            $answers = json_decode($responseJson, true);
            $answers = is_array($answers) ? $answers : [];
            unset($answers['flow_token']);

            $wf = $this->whatsappFlowRecord($node->whatsapp_flow_id, $conversation->business_id);
            $prefix = $wf && ! empty($wf->name) ? Str::slug((string) $wf->name, '_') : null;

            $variables = $session->variables ?? [];
            $collected = [];
            foreach ($answers as $key => $value) {
                if ($value === null || (is_array($value) && ! array_is_list($value))) {
                    continue;
                }
                $str = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) (is_bool($value) ? ($value ? 'true' : 'false') : $value);
                $variables[$key] = $str;
                if ($prefix) {
                    $variables[$prefix.'_'.$key] = $str;
                }
                if (trim($str) !== '') {
                    $collected[] = $str;
                }
            }
            if ($prefix) {
                $variables[$prefix.'_flow_content'] = implode(', ', $collected);
            }

            $session->forceFill(['variables' => $variables, 'pending_flow_token' => null, 'last_user_message_at' => now()])->save();
            $this->hops = 0;
            $this->advanceToNext($session, $node, $conversation);

            return true;
        });
    }

    /**
     * Resume a session parked on a Collect Payment node down `paid` or `expired`.
     * Called by the payments half (C1) when a bot-sourced request is paid/expired.
     * $provider: razorpay | creem. $payment: optional ['id' => …, 'amount' => major units].
     */
    public function resumePaymentSession(string $provider, string $paymentRequestId, string $branch, array $payment = []): bool
    {
        $column = $provider === 'creem' ? 'pending_creem_payment_request_id' : 'pending_payment_request_id';
        $nodeType = $provider === 'creem' ? 'collect_payment_creem' : 'collect_payment';
        $prefix = $provider === 'creem' ? 'creem_' : '';

        $waiting = ConversationBotSession::withoutGlobalScope('business')
            ->where($column, $paymentRequestId)->where('status', ConversationBotSession::WAITING)->first();
        if (! $waiting) {
            return false;
        }

        return Tenant::run($waiting->business_id, function () use ($waiting, $column, $nodeType, $prefix, $paymentRequestId, $branch, $payment) {
            $node = $waiting->current_node_id ? BotNode::find($waiting->current_node_id) : null;
            $conversation = Conversation::find($waiting->conversation_id);
            if (! $node || $node->node_type !== $nodeType || ! $conversation) {
                return false;
            }
            $claimed = ConversationBotSession::whereKey($waiting->id)->where('status', ConversationBotSession::WAITING)
                ->where($column, $paymentRequestId)
                ->update(['status' => ConversationBotSession::ACTIVE, $column => null, 'last_user_message_at' => now()]);
            if ($claimed === 0) {
                return false;
            }

            $variables = $waiting->variables ?? [];
            unset($variables['__'.$prefix.'payment_reminder_at'], $variables['__'.$prefix.'payment_reminder_count']);
            $variables[$prefix.'payment_status'] = $branch;
            if (! empty($payment['id'])) {
                $variables[$prefix.'payment_id'] = (string) $payment['id'];
            }
            if (isset($payment['amount'])) {
                $variables[$prefix.'paid_amount'] = number_format((float) $payment['amount'], 2, '.', '');
            }
            ConversationBotSession::whereKey($waiting->id)->update(['variables' => json_encode($variables)]);

            $this->hops = 0;
            $this->advanceToBranch($waiting->id, $this->edgesFrom($node->id), $branch, $conversation);

            return true;
        });
    }

    // =====================================================================================
    // Inbound parsing / keyword triggers
    // =====================================================================================

    /** @return array{body: string, is_interactive: bool, reply_id: ?string, flow_response: ?string} */
    private function parseInbound(Message $message): array
    {
        $payload = is_array($message->payload) ? $message->payload : [];
        $interactive = is_array($payload['interactive'] ?? null) ? $payload['interactive'] : $payload;
        $reply = $interactive['button_reply'] ?? $interactive['list_reply'] ?? null;
        $nfm = $interactive['nfm_reply'] ?? null;

        $flowResponse = null;
        if (is_array($nfm) && isset($nfm['response_json'])) {
            $flowResponse = is_string($nfm['response_json']) ? $nfm['response_json'] : json_encode($nfm['response_json']);
        }

        $title = is_array($reply) ? ($reply['title'] ?? null) : null;
        $title ??= $payload['button']['text'] ?? null;

        return [
            'body' => (string) ($title ?? $message->text ?? ''),
            'is_interactive' => is_array($reply),
            'reply_id' => is_array($reply) ? ($reply['id'] ?? null) : null,
            'flow_response' => $flowResponse,
        ];
    }

    /** First active flow whose keyword matches (exact matches win over `contains` ones). */
    private function matchKeywordFlow(string $text, bool $exactOnly = false): ?BotFlow
    {
        $normalized = mb_strtolower(trim($text));
        if ($normalized === '') {
            return null;
        }
        $flows = BotFlow::where('is_active', true)->where('trigger_type', 'keyword')->whereNotNull('trigger_keywords')->orderBy('created_at')->get();

        foreach ($flows as $flow) {
            foreach ((array) $flow->trigger_keywords as $kw) {
                if (is_string($kw) && trim($kw) !== '' && mb_strtolower(trim($kw)) === $normalized) {
                    return $flow;
                }
            }
        }
        if ($exactOnly) {
            return null;
        }
        foreach ($flows as $flow) {
            if ($flow->trigger_match !== 'contains') {
                continue;
            }
            foreach ((array) $flow->trigger_keywords as $kw) {
                $kw = is_string($kw) ? mb_strtolower(trim($kw)) : '';
                if ($kw !== '' && preg_match('/(^|[^\p{L}\p{N}])'.preg_quote($kw, '/').'($|[^\p{L}\p{N}])/u', $normalized)) {
                    return $flow;
                }
            }
        }

        return null;
    }

    // =====================================================================================
    // Continue (customer replied to a waiting node)
    // =====================================================================================

    private function continueSession(ConversationBotSession $session, Conversation $conversation, string $messageBody, bool $isInteractive, ?string $replyId): void
    {
        $node = $session->current_node_id ? BotNode::find($session->current_node_id) : null;
        if (! $node) {
            $session->forceFill(['status' => ConversationBotSession::ERROR])->save();
            $this->setBotActive($conversation, false);

            return;
        }
        if ($session->exit_notice_sent) {
            $session->forceFill(['exit_notice_sent' => false])->save();
        }

        $variables = $session->variables ?? [];
        $attrs = $this->contactAttributes($conversation);
        $normalized = mb_strtolower(trim($messageBody));
        $settings = $this->settings->get($conversation->business_id);
        $prompt = fn () => BotText::render((string) ($node->content_text ?? ''), $variables, $attrs);

        // A WhatsApp Flow is open: plain replies don't advance it (the nfm_reply does).
        if ($node->node_type === 'whatsapp_flow') {
            $session->forceFill(['last_user_message_at' => now()])->save();

            return;
        }

        if ($isInteractive) {
            $hasOptions = ($node->node_type === 'message' && count($node->buttons ?? []) > 0)
                || ($node->node_type === 'question' && strtolower((string) ($node->input_type ?? 'text')) !== 'text');
            if (! $hasOptions) {
                $text = $prompt();
                $this->messages->sendText($conversation, $text !== ''
                    ? "That option is no longer valid. Please reply to the current question:\n\n".$text
                    : 'That option is no longer valid. Please type your response to continue.');
                $session->forceFill(['last_user_message_at' => now(), 'step_count' => $session->step_count + 1])->save();

                return;
            }
        }

        $buttons = array_values(array_filter($node->buttons ?? [], fn ($b) => is_string($b) && trim($b) !== ''));
        if ($node->node_type === 'message' && $buttons) {
            // The echoed `opt_N` id beats title matching (titles are truncated in the payload).
            if ($replyId && preg_match('/^opt_(\d+)$/', $replyId, $m) && isset($buttons[(int) $m[1] - 1])) {
                $messageBody = $buttons[(int) $m[1] - 1];
                $normalized = mb_strtolower(trim($messageBody));
            }
            $valid = collect($buttons)->contains(fn ($b) => mb_strtolower(trim($b)) === $normalized);
            $saveKey = trim((string) ($node->save_variable ?? ''));

            if (! $valid) {
                if ($this->hasElseBranchAfter($node->id)) {
                    if ($saveKey !== '') {
                        $this->saveAnswer($session, $conversation, $saveKey, $messageBody);
                    }
                    $session->forceFill(['last_user_message_at' => now()])->save();
                    $this->advanceToNext($session, $node, $conversation);

                    return;
                }
                $this->handleInvalidReply($session, $conversation, $settings, "Please choose one of the options below:\n\n".$prompt(), $buttons);

                return;
            }

            if ($saveKey !== '') {
                $this->saveAnswer($session, $conversation, $saveKey, $messageBody);
            }
            $session->forceFill(['last_user_message_at' => now()])->save();
            $this->advanceByOption($session, $node, $conversation, $this->optionIndex($buttons, $normalized));

            return;
        }

        $optionIndex = null;
        if ($node->node_type === 'question') {
            $saveKey = trim((string) ($node->save_variable ?? ''));
            $inputType = strtolower((string) ($node->input_type ?? 'text'));
            $choiceSource = strtolower((string) ($node->choice_source ?? ''));

            if ($choiceSource === 'webhook_list') {
                $this->handleWebhookListAnswer($session, $node, $conversation, $variables, $saveKey, $messageBody, $replyId, $settings, $attrs);

                return;
            }

            if ($choiceSource === 'date' && $normalized === mb_strtolower(self::VIEW_MORE_DATES)) {
                $variables['__date_page'] = (string) (((int) ($variables['__date_page'] ?? 0)) + 1);
                $session->forceFill(['variables' => $variables, 'last_user_message_at' => now(), 'step_count' => $session->step_count + 1])->save();
                $this->executeNode($session->id, $node, $conversation);

                return;
            }

            if ($inputType !== 'text') {
                $choices = $this->questionChoices($node, $variables, $conversation);
                if ($replyId && preg_match('/^opt_(\d+)$/', $replyId, $m) && isset($choices[(int) $m[1] - 1])) {
                    $messageBody = $choices[(int) $m[1] - 1];
                    $normalized = mb_strtolower(trim($messageBody));
                }
                if ($choices && ! collect($choices)->contains(fn ($c) => mb_strtolower(trim($c)) === $normalized)) {
                    if ($this->hasElseBranchAfter($node->id)) {
                        if ($saveKey !== '') {
                            $this->saveAnswer($session, $conversation, $saveKey, $messageBody);
                        }
                        $session->forceFill(['last_user_message_at' => now()])->save();
                        $this->advanceToNext($session, $node, $conversation);

                        return;
                    }
                    $this->handleInvalidReply($session, $conversation, $settings,
                        "That is not a valid option. Please choose from the list below:\n\n".$prompt(), $choices);

                    return;
                }
                // Only manual choices get their own branches in the builder.
                if (in_array($choiceSource, ['', 'manual'], true)) {
                    $optionIndex = $this->optionIndex($choices, $normalized);
                }
            }

            if ($problem = BotRules::answerProblem($inputType, $messageBody)) {
                $this->messages->sendText($conversation, $problem."\n\n".$prompt());
                $session->forceFill(['last_user_message_at' => now()])->save();

                return;
            }
            $phoneDigits = $inputType === 'phone' ? BotRules::phoneDigits($messageBody) : null;

            if ($saveKey !== '') {
                $value = match ($saveKey) {
                    'appointment_date' => $this->parseDateChoiceLabel($messageBody) ?? $messageBody,
                    'appointment_slot' => $this->normalizeTimeInput($messageBody) ?? $messageBody,
                    default => $phoneDigits ?? $messageBody,
                };
                $this->saveAnswer($session, $conversation, $saveKey, $value, $choiceSource === 'date' ? ['__date_page' => '0'] : []);
            }
        }

        $session->forceFill(['last_user_message_at' => now()])->save();
        $this->advanceByOption($session, $node, $conversation, $optionIndex);
    }

    /** Zero-based index of the option matching the (normalized) reply, or null. */
    private function optionIndex(array $options, string $normalized): ?int
    {
        foreach (array_values($options) as $i => $option) {
            if (is_string($option) && mb_strtolower(trim($option)) === $normalized) {
                return $i;
            }
        }

        return null;
    }

    /**
     * After a picked button/choice: follow that option's edge (condition_value `opt_N`, 1-based),
     * else the default (unlabelled) edge. A flow without option edges behaves exactly as before.
     */
    private function advanceByOption(ConversationBotSession $session, BotNode $node, Conversation $conversation, ?int $index): void
    {
        $edges = $this->edgesFrom($node->id);
        $hasOptionEdges = $edges->contains(fn (BotEdge $e) => is_string($e->condition_value) && str_starts_with($e->condition_value, 'opt_'));
        if ($index === null || ! $hasOptionEdges) {
            $this->advanceToNext($session, $node, $conversation);

            return;
        }
        $this->advanceToBranch($session->id, $edges, 'opt_'.($index + 1), $conversation);
    }

    /** Store an answer in the session variables and mirror it onto the contact's attributes. */
    private function saveAnswer(ConversationBotSession $session, Conversation $conversation, string $key, string $value, array $extra = []): void
    {
        $session->refresh();
        $session->forceFill(['variables' => array_merge($session->variables ?? [], [$key => $value], $extra), 'last_user_message_at' => now()])->save();
        if (! str_starts_with($key, '__')) {
            $this->upsertContactAttribute($conversation, $key, $value);
        }
    }

    /**
     * A reply that matched no option. With the fallback enabled, send the fallback message
     * (re-showing the options) and count it — after `fallback_max_triggers` the chatbot ends.
     */
    private function handleInvalidReply(ConversationBotSession $session, Conversation $conversation, array $settings, string $defaultBody, array $options): void
    {
        $useFallback = ! empty($settings['fallback_enabled']) && trim((string) ($settings['fallback_message'] ?? '')) !== '';
        $this->messages->sendText($conversation, $useFallback ? (string) $settings['fallback_message'] : $defaultBody, $options ?: null);

        if (! $useFallback) {
            $session->forceFill(['last_user_message_at' => now(), 'step_count' => $session->step_count + 1])->save();

            return;
        }

        $count = ((int) $session->fallback_count) + 1;
        if ($count >= max(1, (int) ($settings['fallback_max_triggers'] ?? 3))) {
            $session->forceFill(['status' => ConversationBotSession::COMPLETED, 'completed_at' => now(), 'fallback_count' => 0, 'last_user_message_at' => now()])->save();
            $this->setBotActive($conversation, false);
            $this->recordEnded($conversation, $session->flow_id);

            return;
        }
        $session->forceFill(['fallback_count' => $count, 'last_user_message_at' => now(), 'step_count' => $session->step_count + 1])->save();
    }

    /** True when the node right after $nodeId is a Condition with an ELSE (default) branch. */
    private function hasElseBranchAfter(string $nodeId): bool
    {
        $nextId = $this->edgesFrom($nodeId)->first()?->target_node_id;
        $next = $nextId ? BotNode::find($nextId) : null;
        if (! $next || $next->node_type !== 'condition') {
            return false;
        }

        return $this->edgesFrom($next->id)->contains(fn (BotEdge $e) => in_array($e->condition_value, [null, '', 'default'], true) && $e->target_node_id);
    }

    private function handleWebhookListAnswer(ConversationBotSession $session, BotNode $node, Conversation $conversation, array $variables,
        string $saveKey, string $messageBody, ?string $replyId, array $settings, array $attrs): void
    {
        $options = $this->webhookListOptions($node, $variables);
        $picked = WebhookRequestBuilder::pickedOption($options, $messageBody, $replyId);

        if (WebhookRequestBuilder::isViewMore($picked)) {
            $pageKey = WebhookRequestBuilder::optionsPageVariableKey($saveKey);
            $variables[$pageKey] = (string) ($this->readOptionPage($variables, $saveKey) + 1);
            $session->forceFill(['variables' => $variables, 'last_user_message_at' => now(), 'step_count' => $session->step_count + 1])->save();
            $this->executeNode($session->id, $node, $conversation);

            return;
        }

        if (! $picked) {
            if ($this->hasElseBranchAfter($node->id)) {
                if ($saveKey !== '') {
                    $variables[$saveKey] = '';
                }
                $session->forceFill(['variables' => $variables, 'last_user_message_at' => now()])->save();
                $this->advanceToNext($session, $node, $conversation);

                return;
            }
            $this->handleInvalidReply($session, $conversation, $settings,
                "That is not a valid option. Please choose from the list below:\n\n".BotText::render((string) ($node->content_text ?? ''), $variables, $attrs),
                array_column($options, 'label'));

            return;
        }

        if ($saveKey !== '') {
            $variables[$saveKey] = $picked['value'];
            $variables[WebhookRequestBuilder::optionsPageVariableKey($saveKey)] = '0';
        }
        $session->forceFill(['variables' => $variables, 'last_user_message_at' => now()])->save();
        $this->advanceToNext($session, $node, $conversation);
    }

    // =====================================================================================
    // Execute
    // =====================================================================================

    private function executeNode(string $sessionId, BotNode $node, Conversation $conversation): void
    {
        if (++$this->hops > self::MAX_HOPS) {
            $this->haltFlow($sessionId, $conversation, $node->id, 'too many steps without waiting for the customer (loop?)');

            return;
        }

        $session = ConversationBotSession::find($sessionId);
        if (! $session) {
            return;
        }
        $variables = $session->variables ?? [];
        $attrs = $this->contactAttributes($conversation);
        $render = fn (?string $t) => BotText::render((string) $t, $variables, $attrs);
        $next = fn () => $this->advanceToNext(ConversationBotSession::find($sessionId), $node, $conversation);

        switch ($node->node_type) {
            case 'message':
                $this->executeMessage($sessionId, $node, $conversation, $render((string) $node->content_text), $next);

                return;

            case 'question':
                $text = $render($node->content_text);
                $choices = $this->questionChoices($node, $variables, $conversation);
                if (! $choices && strtolower((string) $node->choice_source) === 'webhook_list') {
                    if ($this->hasElseBranchAfter($node->id)) {
                        $next();
                    } else {
                        $this->haltFlow($sessionId, $conversation, $node->id, 'webhook option list resolved empty');
                    }

                    return;
                }
                if (! $this->succeeded($this->messages->sendText($conversation, $text, $choices ?: null))) {
                    $this->haltFlow($sessionId, $conversation, $node->id, 'question send failed');

                    return;
                }
                ConversationBotSession::whereKey($sessionId)->increment('step_count');

                return; // wait for the answer

            case 'condition':
                $this->advanceToBranch($sessionId, $this->edgesFrom($node->id), (string) BotRules::match($node->conditions ?? [], $variables, $attrs, $this->tagNames($conversation)), $conversation);

                return;

            case 'webhook':
                $this->executeWebhook($sessionId, $node, $conversation, $variables, $attrs, $next);

                return;

            case 'google_sheet':
                $this->executeGoogleSheet($node, $conversation, $render);
                $next();

                return;

            case 'whatsapp_flow':
                $wf = $this->whatsappFlowRecord($node->whatsapp_flow_id, $conversation->business_id);
                if (! $wf || empty($wf->meta_flow_id)) {
                    if ($node->fallback_enabled && $node->fallback_message) {
                        $this->messages->sendText($conversation, $render($node->fallback_message));
                    }
                    $next();

                    return;
                }
                $token = $sessionId.'.'.$node->id.'.'.Str::uuid();
                $sent = $this->messages->sendFlow($conversation, [
                    'meta_flow_id' => $wf->meta_flow_id, 'flow_token' => $token,
                    'body' => $render($node->content_text) ?: ' ', 'header' => $node->header_text ? $render($node->header_text) : null,
                    'footer' => $node->footer_text ?: null, 'button_text' => $node->button_text ?: 'Open',
                    'first_screen' => $wf->meta_entry_screen_id ?? null,
                ]);
                if (! $this->succeeded($sent)) {
                    $this->haltFlow($sessionId, $conversation, $node->id, 'flow message send failed');

                    return;
                }
                ConversationBotSession::whereKey($sessionId)->update(['pending_flow_token' => $token, 'current_node_id' => $node->id]);
                ConversationBotSession::whereKey($sessionId)->increment('step_count');

                return; // resumes on the nfm_reply

            case 'subscribe':
            case 'unsubscribe':
                Contact::whereKey($conversation->contact_id)->update(['allow_campaign' => $node->node_type === 'subscribe']);
                $next();

                return;

            case 'update_attribute':
                $sessionVars = [];
                foreach ($node->attribute_updates ?? [] as $item) {
                    $key = trim((string) ($item['attribute'] ?? ''));
                    if ($key === '') {
                        continue;
                    }
                    $value = $render((string) ($item['value'] ?? ''));
                    if (($item['type'] ?? null) === 'variable') {
                        $sessionVars[$key] = $value;
                    } else {
                        $this->upsertContactAttribute($conversation, $key, $value);
                    }
                }
                if ($sessionVars) {
                    $fresh = ConversationBotSession::find($sessionId);
                    $fresh->forceFill(['variables' => array_merge($fresh->variables ?? [], $sessionVars)])->save();
                }
                $next();

                return;

            case 'set_tags':
                $tagIds = [];
                foreach ($node->tags ?? [] as $name) {
                    if (is_string($name) && trim($name) !== '') {
                        $tagIds[] = Tag::firstOrCreate(['name' => mb_substr(trim($name), 0, 100)])->id;
                    }
                }
                if ($tagIds) {
                    $conversation->tags()->syncWithoutDetaching($tagIds);
                }
                $next();

                return;

            case 'assign_team':
                $this->executeAssignTeam($node, $conversation);
                $next();

                return;

            case 'assign_user':
                $raw = $node->assigned_user_id;
                if (! $raw || $raw === 'bot') {
                    $this->assign($conversation, ['assignee_id' => null]);
                    $this->setBotActive($conversation, true);
                } elseif ($this->isBusinessMember($raw, $conversation->business_id)) {
                    $this->assign($conversation, ['assignee_id' => $raw, 'assigned_at' => now()]);
                }
                $next();

                return;

            case 'trigger_chatbot':
                $target = $node->trigger_flow_id ? BotFlow::find($node->trigger_flow_id) : null;
                if (! $target || $target->id === $node->flow_id || $target->isVoice()) {
                    $next();

                    return;
                }
                $this->recordEnded($conversation, $node->flow_id);
                $this->startSession($conversation, $target->id);

                return;

            case 'update_chat_status':
                $status = match ($node->chat_status) {
                    'pending' => 'pending',
                    'solved', 'resolved' => 'resolved',
                    'closed' => 'closed',
                    default => 'open',
                };
                $current = Conversation::find($conversation->id);
                if ($current && $current->status !== $status) {
                    $updates = ['status' => $status];
                    if ($status === 'resolved') {
                        $updates += ['resolved_at' => now(), 'resolved_by' => null];
                    } elseif (in_array($current->status, ['resolved', 'closed'], true)) {
                        $updates += ['resolved_at' => null, 'resolved_by' => null];
                    }
                    Conversation::whereKey($conversation->id)->update($updates);
                }
                $next();

                return;

            case 'template':
                $template = $node->template_id ? MessageTemplate::find($node->template_id) : null;
                if ($node->template_id) {
                    $components = $template ? $this->templateComponents($template, $node->notify_template_variables, $render) : [];
                    if (! $template || ! $this->succeeded($this->messages->sendTemplate($conversation, $template, $components))) {
                        $this->haltFlow($sessionId, $conversation, $node->id, 'template send failed');

                        return;
                    }
                }
                $next();

                return;

            case 'time_delay':
                $delay = max(0, (int) ($node->delay_seconds ?? 0));
                if ($delay <= 0) {
                    $next();

                    return;
                }
                ConversationBotSession::whereKey($sessionId)->update([
                    'status' => ConversationBotSession::WAITING, 'current_node_id' => $node->id, 'resume_at' => now()->addSeconds($delay),
                ]);
                ResumeBotDelayJob::dispatch($sessionId)->delay(now()->addSeconds($delay));

                return; // resumes via ResumeBotDelayJob / bot:process-delays

            case 'wait_reply':
                $until = now()->addMinutes(max(1, (int) ($node->wait_minutes ?? 60)));
                ConversationBotSession::whereKey($sessionId)->update([
                    'status' => ConversationBotSession::WAITING, 'current_node_id' => $node->id, 'resume_at' => $until,
                ]);
                ResumeBotDelayJob::dispatch($sessionId)->delay($until);

                return; // resumes on the next message (resumeWithReply) or when the time is up

            case 'end_session':
                $text = $render($node->content_text);
                if (trim($text) !== '' && ! $this->succeeded($this->messages->sendText($conversation, $text))) {
                    $this->haltFlow($sessionId, $conversation, $node->id, 'closing message send failed');

                    return;
                }
                $this->completeSession($sessionId, $conversation);

                return;

            case 'search_product':
                $this->executeSearchProduct($sessionId, $node, $conversation, $variables, $attrs, $render);

                return;

            case 'create_deal':
                $this->advanceToBranch($sessionId, $this->edgesFrom($node->id), $this->createDeal($node, $conversation, $render) ? 'created' : 'error', $conversation);

                return;

            case 'catalog':
            case 'product':
                $ids = $node->node_type === 'catalog' ? array_slice($node->catalog_set_ids ?? [], 0, 1) : ($node->product_ids ?? []);
                if ($ids) {
                    $sent = $this->messages->sendCatalog($conversation, $node->node_type === 'catalog' ? 'set' : 'product', $ids,
                        $node->node_type === 'catalog' ? ($render($node->content_text) ?: null) : null,
                        $node->node_type === 'catalog' ? ($node->label ?: null) : null);
                    if (! $this->succeeded($sent)) {
                        $this->haltFlow($sessionId, $conversation, $node->id, $node->node_type.' send failed');

                        return;
                    }
                }
                $next();

                return;

            case 'notify_number':
                $this->executeNotifyNumber($node, $conversation, $render);
                $next();

                return;

            case 'collect_payment':
            case 'collect_payment_creem':
                $this->executeCollectPayment($sessionId, $node, $conversation, $variables, $attrs);

                return;

            case 'start-ai-agent':
                // Hand the chat to the AI agent: the bot steps aside.
                ConversationBotSession::whereKey($sessionId)->update(['status' => ConversationBotSession::HANDED_OFF, 'handed_off_at' => now()]);
                $this->setBotActive($conversation, false);
                $this->recordEnded($conversation, $node->flow_id);
                if (class_exists(AiAgentService::class)) {
                    try {
                        app(AiAgentService::class)->activate($conversation->fresh(), $node->ai_chatbot_id);
                    } catch (\Throwable $e) {
                        Log::warning('[bot.engine] AI agent activation failed', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
                    }
                }

                return;

            default:
                $next();
        }
    }

    private function executeMessage(string $sessionId, BotNode $node, Conversation $conversation, string $text, callable $next): void
    {
        $buttons = array_values(array_filter($node->buttons ?? [], fn ($b) => is_string($b) && trim($b) !== ''));
        $media = $this->nodeMediaList($node);
        $hasText = trim($text) !== '';

        // "Together": the text rides as the first media's caption (no buttons, fits a caption).
        $together = $node->media_with_caption !== false && ! $buttons && $hasText && $media && mb_strlen($text) <= 1024;

        $failed = false;
        if ($together) {
            foreach ($media as $i => $m) {
                if (! $this->succeeded($this->messages->sendMedia($conversation, $m['sys_filename'], $m['type'], $i === 0 ? $text : null, $m['name']))) {
                    $failed = true;
                    break;
                }
            }
        } else {
            foreach ($media as $m) {
                if (! $this->succeeded($this->messages->sendMedia($conversation, $m['sys_filename'], $m['type'], null, $m['name']))) {
                    $failed = true;
                    break;
                }
            }
            if (! $failed && ($hasText || $buttons || ! $media)) {
                $failed = ! $this->succeeded($this->messages->sendText($conversation, $text, $buttons ?: null));
            }
        }

        if ($failed) {
            $this->haltFlow($sessionId, $conversation, $node->id, 'message send failed');

            return;
        }
        if ($buttons) {
            ConversationBotSession::whereKey($sessionId)->increment('step_count');

            return; // wait for a button reply
        }
        $next();
    }

    private function executeWebhook(string $sessionId, BotNode $node, Conversation $conversation, array $variables, array $attrs, callable $next): void
    {
        $status = null; // stays null on timeout / DNS failure / refused host → `default` branch
        if (trim((string) $node->webhook_url) !== '') {
            try {
                $result = WebhookRequestBuilder::execute([
                    'url' => $node->webhook_url, 'method' => $node->webhook_method ?? 'POST',
                    'headers' => $node->webhook_headers, 'query_params' => $node->webhook_query_params,
                    'body_type' => $node->webhook_body_type, 'body_template' => $node->webhook_body_template,
                    'body_content_type' => $node->webhook_body_content_type, 'body_params' => $node->webhook_body_params,
                    'variables' => $variables, 'contact_attributes' => $attrs,
                ]);
                $status = $result['response']->status();

                $mappings = $node->webhook_response_variables ?? [];
                if ($mappings && $result['response_text'] !== '') {
                    $fresh = ConversationBotSession::find($sessionId);
                    [$vars, $attrUpdates] = WebhookRequestBuilder::processMappings($result['response_text'], $mappings, $fresh->variables ?? []);
                    $fresh->forceFill(['variables' => $vars])->save();
                    foreach ($attrUpdates as $a) {
                        $this->upsertContactAttribute($conversation, $a['key'], $a['value']);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[bot.engine] webhook request failed', ['node_id' => $node->id, 'error' => $e->getMessage()]);
            }
        }

        if (! empty($node->webhook_expected_statuses)) {
            $this->advanceToBranch($sessionId, $this->edgesFrom($node->id), $status === null ? 'default' : (string) $status, $conversation);

            return;
        }
        $next();
    }

    /** Append a row through the Google connector (sub-agent D) when it is available. */
    private function executeGoogleSheet(BotNode $node, Conversation $conversation, callable $render): void
    {
        $cells = $node->row_values ?? [];
        if (! $node->spreadsheet_id || ! $node->sheet_name || ! $cells) {
            Log::warning('[bot.engine] Google Sheet node not fully configured; skipping', ['node_id' => $node->id]);

            return;
        }
        $headers = array_map(fn ($c) => (string) ($c['name'] ?? ''), $cells);
        $row = array_map(fn ($c) => $render((string) ($c['value'] ?? '')), $cells);

        $service = 'App\\Services\\Connectors\\GoogleSheetsService';
        if (! class_exists($service) || ! method_exists($service, 'appendValues')) {
            Log::warning('[bot.engine] Google Sheets connector unavailable; row not appended', ['node_id' => $node->id]);

            return;
        }
        try {
            app($service)->appendValues($conversation->business_id, $node->spreadsheet_id, $node->sheet_name, [$row], $headers);
        } catch (\Throwable $e) {
            Log::error('[bot.engine] Google Sheet append failed', ['node_id' => $node->id, 'error' => $e->getMessage()]);
        }
    }

    /** Look products up by the customer's last message (or a saved answer) and send the matches. */
    private function executeSearchProduct(string $sessionId, BotNode $node, Conversation $conversation, array $variables, array $attrs, callable $render): void
    {
        $query = self::productQuery($node, $variables, $attrs) ?? '';
        if ($node->search_source !== 'variable') {
            $last = Message::where('conversation_id', $conversation->id)->where('direction', 'inbound')->orderByDesc('created_at')->first();
            $query = $last ? $this->parseInbound($last)['body'] : '';
        }
        $products = app(ProductSearch::class)->find($query, min(max((int) ($node->search_limit ?? 5), 1), 10));
        if ($products->isNotEmpty()) {
            if (! $this->succeeded($this->messages->sendFoundProducts($conversation, $products, $render($node->content_text) ?: null))) {
                $this->haltFlow($sessionId, $conversation, $node->id, 'found products send failed');

                return;
            }
            $key = trim((string) $node->save_variable);
            if ($key !== '') {
                $session = ConversationBotSession::find($sessionId);
                $session->forceFill(['variables' => array_merge($session->variables ?? [], [$key => $products->pluck('name')->implode(', ')])])->save();
            }
        }
        $this->advanceToBranch($sessionId, $this->edgesFrom($node->id), $products->isNotEmpty() ? 'found' : 'not_found', $conversation);
    }

    /** The saved answer a Search product step looks up; null when it uses the customer's last message. */
    public static function productQuery(BotNode $node, array $variables, array $attrs): ?string
    {
        if ($node->search_source !== 'variable') {
            return null;
        }
        $key = WebhookRequestBuilder::normalizeVariableName((string) $node->search_variable);

        return WebhookRequestBuilder::resolveCi($variables, $key) ?? WebhookRequestBuilder::resolveCi($attrs, $key) ?? '';
    }

    /** The stage a Create deal step puts its deal in: the chosen one, else the first open stage of the pipeline. */
    public static function dealStage(BotNode $node): ?PipelineStage
    {
        $pipeline = $node->deal_pipeline_id ?: Pipeline::query()->where('is_default', true)->value('id');
        $stages = PipelineStage::query()->where('pipeline_id', $pipeline)->orderBy('position')->get();

        return $node->deal_stage_id ? $stages->firstWhere('id', $node->deal_stage_id) : $stages->firstWhere('type', PipelineStage::OPEN);
    }

    /** "1,499.00" / "{{budget}}" → the amount, 0 when there is no number in it. */
    public static function dealValue(string $rendered): float
    {
        $number = preg_replace('/[^\d.]/', '', $rendered);

        return is_numeric($number) ? min((float) $number, 9999999999.0) : 0.0;
    }

    private function createDeal(BotNode $node, Conversation $conversation, callable $render): bool
    {
        try {
            $pipelines = app(PipelineService::class);
            $pipelines->ensureDefault();
            $stage = self::dealStage($node);
            if (! $stage) {
                throw new \RuntimeException('the pipeline or stage no longer exists');
            }
            $owner = Conversation::whereKey($conversation->id)->value('assignee_id');
            $contact = Contact::find($conversation->contact_id);
            $pipelines->createDeal([
                'stage_id' => $stage->id,
                'title' => mb_substr(trim($render($node->deal_title)) ?: 'Deal with '.($contact?->label() ?: 'a customer'), 0, 255),
                'value' => self::dealValue($render((string) $node->deal_value)),
                'contact_id' => $conversation->contact_id,
                'owner_id' => $owner && $this->isBusinessMember($owner, $conversation->business_id) ? $owner : null,
            ], null);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[bot.engine] deal not created', ['node_id' => $node->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Names of the tags on the contact and on the chat. */
    private function tagNames(Conversation $conversation): array
    {
        return Contact::find($conversation->contact_id)?->tags()->pluck('name')
            ->merge($conversation->tags()->pluck('name'))->unique()->values()->all() ?? [];
    }

    /** Body parameters of a template from the step's {"1": "{{name}}"} map. A template without variables gets none. */
    private function templateComponents(MessageTemplate $template, ?array $vars, callable $render): array
    {
        $params = collect($vars ?? [])->map(fn ($v) => $render((string) $v))->sortKeys(SORT_NATURAL)
            ->map(fn ($v, $k) => ($template->parameter_format === 'named' && ! ctype_digit((string) $k))
                ? ['type' => 'text', 'parameter_name' => (string) $k, 'text' => $v !== '' ? $v : '-']
                : ['type' => 'text', 'text' => $v !== '' ? $v : '-'])->values()->all();

        return $params ? [['type' => 'body', 'parameters' => $params]] : [];
    }

    private function executeAssignTeam(BotNode $node, Conversation $conversation): void
    {
        $teamId = ($node->team_ids ?? [])[0] ?? null;
        if (! $teamId || ! Team::whereKey($teamId)->exists()) {
            return;
        }
        // Contacts have no owner column here, so "direct lead to owner" falls back to round robin.
        $assigneeId = $node->assignment_type === 'round_robin' ? $this->pickRoundRobinUser($teamId, $conversation->business_id) : null;
        $this->assign($conversation, ['team_id' => $teamId, 'assignee_id' => $assigneeId] + ($assigneeId ? ['assigned_at' => now()] : []));
    }

    /** The active team member with the fewest open/pending conversations. */
    private function pickRoundRobinUser(string $teamId, string $businessId): ?string
    {
        $userIds = DB::table('team_user')->join('users', 'users.id', '=', 'team_user.user_id')
            ->join('business_user', function ($j) use ($businessId) {
                $j->on('business_user.user_id', '=', 'users.id')->where('business_user.business_id', $businessId);
            })
            ->where('team_user.team_id', $teamId)->where('users.is_active', true)->where('business_user.is_active', true)
            ->pluck('users.id')->unique()->values();
        if ($userIds->isEmpty()) {
            return null;
        }
        $loads = Conversation::whereIn('assignee_id', $userIds)->whereIn('status', ['open', 'pending'])
            ->selectRaw('assignee_id, COUNT(*) as c')->groupBy('assignee_id')->pluck('c', 'assignee_id');

        return $userIds->sortBy(fn ($id) => (int) ($loads[$id] ?? 0))->first();
    }

    private function isBusinessMember(string $userId, string $businessId): bool
    {
        return Str::isUuid($userId) && DB::table('business_user')->where('business_id', $businessId)->where('user_id', $userId)->exists();
    }

    private function assign(Conversation $conversation, array $updates): void
    {
        Conversation::whereKey($conversation->id)->update($updates);
        $fresh = Conversation::find($conversation->id);
        if ($fresh && class_exists(ConversationAssigned::class)) {
            try {
                event(new ConversationAssigned($fresh));
            } catch (\Throwable $e) {
                Log::warning('[bot.engine] ConversationAssigned dispatch failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /** Staff alert to a fixed number (template or custom text). A failure is reported; the flow continues. */
    private function executeNotifyNumber(BotNode $node, Conversation $conversation, callable $render): void
    {
        $type = $node->notify_message_type ?: 'template';
        $phone = preg_replace('/\D/', '', (string) $node->notify_phone);
        if ($phone === '') {
            Log::warning('[bot.engine] Notify Number node not configured; skipping', ['node_id' => $node->id]);

            return;
        }
        $to = preg_replace('/\D/', '', (string) $node->notify_country_code).$phone;
        $business = Business::find($conversation->business_id);
        $wa = app(WhatsAppCloudService::class);

        $sendTemplate = function (?string $templateId, ?array $vars) use ($wa, $business, $to, $render) {
            $template = $templateId ? MessageTemplate::find($templateId) : null;
            if (! $template) {
                throw new \RuntimeException('template_missing');
            }
            $wa->sendTemplate($business, $to, $template->name, $template->language, $this->templateComponents($template, $vars, $render));
        };

        try {
            if ($type === 'template') {
                $sendTemplate($node->notify_template_id, $node->notify_template_variables);
            } elseif ($type === 'custom_text') {
                $text = $render((string) $node->content_text);
                if (trim($text) === '') {
                    throw new \RuntimeException('empty_text');
                }
                try {
                    $wa->sendText($business, $to, $text);
                } catch (\Throwable $e) {
                    // Outside the number's 24h window only a template gets through.
                    if (! $node->notify_fallback_template_id) {
                        throw $e;
                    }
                    $sendTemplate($node->notify_fallback_template_id, $node->notify_fallback_template_variables);
                }
            } elseif ($node->notify_fallback_template_id) {
                // Reply materials live in the core half; send the configured template instead.
                $sendTemplate($node->notify_fallback_template_id, $node->notify_fallback_template_variables);
            } else {
                throw new \RuntimeException("unsupported notify type {$type}");
            }
        } catch (\Throwable $e) {
            Log::warning('[bot.engine] Notify Number alert failed; continuing flow', ['node_id' => $node->id, 'error' => $e->getMessage()]);
            $this->messages->recordActivity($conversation, ['event' => 'notify_failed', 'bot' => $this->flowName($node->flow_id), 'to' => $to, 'reason' => 'send_failed', 'detail' => $e->getMessage()]);
            try {
                if ($business?->owner_user_id) {
                    app(NotificationService::class)->notify($conversation->business_id, [$business->owner_user_id],
                        'system', 'Chatbot alert not sent', "The alert to {$to} was not sent: ".$e->getMessage(), ['conversation_id' => $conversation->id]);
                }
            } catch (\Throwable) {
                // best effort
            }
        }
    }

    /** Collect Payment (Razorpay / Creem) through the payments half (C1). Waits for paid/expired. */
    private function executeCollectPayment(string $sessionId, BotNode $node, Conversation $conversation, array $variables, array $attrs): void
    {
        $creem = $node->node_type === 'collect_payment_creem';
        $prefix = $creem ? 'creem_' : '';
        $skip = function (string $reason) use ($sessionId, $node, $conversation) {
            Log::warning('[bot.engine] Collect Payment skipped', ['node_id' => $node->id, 'reason' => $reason]);
            $this->advanceToBranch($sessionId, $this->edgesFrom($node->id), 'default', $conversation);
        };

        if (! Conversation::find($conversation->id)?->isWindowOpen()) {
            $skip('outside the 24h messaging window');

            return;
        }

        // A saved (shared) request: send its link and continue — a payment can't be attributed to this customer.
        if ($node->payment_source === 'saved') {
            $table = $creem ? 'creem_payment_requests' : 'payment_requests';
            $saved = ($node->payment_request_id && Schema::hasTable($table))
                ? DB::table($table)->where('id', $node->payment_request_id)->where('business_id', $conversation->business_id)->where('status', 'active')->first()
                : null;
            if (! $saved) {
                $skip('the saved payment request is missing or no longer active');

                return;
            }
            $url = (string) ($creem ? ($saved->checkout_url ?? '') : ($saved->short_url ?? ''));
            $vars = $variables + [];
            $vars[$prefix.'payment_request_id'] = $saved->id;
            $vars[$prefix.'payment_status'] = 'sent';
            $vars[$prefix.'payment_url'] = $url;
            $text = trim(BotText::render((string) $node->content_text, $vars, $attrs));
            if ($url !== '' && ! str_contains($text, $url)) {
                $text = trim($text."\n".$url);
            }
            if (! $this->succeeded($this->messages->sendText($conversation, $text))) {
                $this->haltFlow($sessionId, $conversation, $node->id, 'saved payment request send failed');

                return;
            }
            ConversationBotSession::whereKey($sessionId)->update(['variables' => json_encode($vars)]);
            $this->advanceToNext(ConversationBotSession::find($sessionId), $node, $conversation);

            return;
        }

        $raw = $node->payment_amount_mode === 'variable'
            ? preg_replace('/[^\d.]/', '', BotText::render((string) $node->payment_amount_variable, $variables, $attrs))
            : (string) ($node->payment_amount ?? '');
        $amount = is_numeric($raw) ? (float) $raw : 0.0;
        if ($amount <= 0) {
            $skip("invalid amount \"{$raw}\"");

            return;
        }

        $service = $creem ? 'App\\Services\\Payments\\CreemPaymentRequestService' : 'App\\Services\\Payments\\RazorpayPaymentRequestService';
        if (! class_exists($service)) {
            $skip(($creem ? 'Creem' : 'Razorpay').' payments are not available');

            return;
        }

        $description = trim(BotText::render((string) $node->payment_description, $variables, $attrs))
            ?: ($creem ? 'Payment of '.number_format($amount, 2) : 'Payment of ₹'.number_format($amount, 2));
        $vars = $variables;
        $vars[$prefix.'payment_status'] = 'pending';
        $vars[$prefix.'payment_amount'] = number_format($amount, 2, '.', '');

        try {
            $request = app($service)->createForConversation($conversation, [
                'kind' => $node->payment_kind === 'payment_link' ? 'payment_link' : 'qr_code',
                'amount' => $amount,
                'currency' => $creem ? null : 'INR',
                'description' => $description,
                'expiry_minutes' => max(2, (int) ($node->payment_expiry_minutes ?? 30)),
                'message' => trim(BotText::render((string) $node->content_text, $vars, $attrs)) ?: null,
                'bot_session_id' => $sessionId,
                'bot_node_id' => $node->id,
            ], 'bot');
        } catch (\Throwable $e) {
            $skip($e->getMessage());

            return;
        }
        if (! $request?->getKey()) {
            $skip('the payment request could not be created');

            return;
        }

        $vars[$prefix.'payment_request_id'] = (string) $request->getKey();
        $vars[$prefix.'payment_url'] = (string) ($request->short_url ?? $request->checkout_url ?? '');
        ConversationBotSession::whereKey($sessionId)->update([
            'status' => ConversationBotSession::WAITING, 'current_node_id' => $node->id, 'resume_at' => null,
            ($creem ? 'pending_creem_payment_request_id' : 'pending_payment_request_id') => (string) $request->getKey(),
            'variables' => json_encode($vars),
        ]);
        // resumes via resumePaymentSession()
    }

    /** Re-send a pending payment link at most once per cooldown; give up (expired branch) after a few nudges. */
    private function remindPendingPayment(ConversationBotSession $session, Conversation $conversation): void
    {
        $creem = (bool) $session->pending_creem_payment_request_id;
        $requestId = $creem ? $session->pending_creem_payment_request_id : $session->pending_payment_request_id;
        $provider = $creem ? 'creem' : 'razorpay';
        $prefix = $creem ? 'creem_' : '';
        $table = $creem ? 'creem_payment_requests' : 'payment_requests';

        $request = Schema::hasTable($table) ? DB::table($table)->where('id', $requestId)->first() : null;
        if ($request && ($request->status ?? 'active') !== 'active') {
            $this->resumePaymentSession($provider, $requestId, $request->status === 'paid' ? 'paid' : 'expired');

            return;
        }

        $variables = $session->variables ?? [];
        $atKey = '__'.$prefix.'payment_reminder_at';
        $countKey = '__'.$prefix.'payment_reminder_count';
        if (time() - (int) ($variables[$atKey] ?? 0) < self::PAYMENT_REMINDER_COOLDOWN_SECONDS) {
            $session->forceFill(['last_user_message_at' => now()])->save();

            return;
        }
        $sent = ((int) ($variables[$countKey] ?? 0)) + 1;
        if ($sent > self::PAYMENT_MAX_REMINDERS) {
            $this->resumePaymentSession($provider, $requestId, 'expired');

            return;
        }
        $variables[$atKey] = (string) time();
        $variables[$countKey] = (string) $sent;
        $session->forceFill(['variables' => $variables, 'last_user_message_at' => now()])->save();

        $url = (string) ($variables[$prefix.'payment_url'] ?? '');
        $this->messages->sendText($conversation, $url !== ''
            ? "We're still waiting for your payment. You can pay here:\n".$url
            : "We're still waiting for your payment — please scan the QR code above to pay.");
    }

    // =====================================================================================
    // Graph traversal
    // =====================================================================================

    private function edgesFrom(string $nodeId): Collection
    {
        return BotEdge::where('source_node_id', $nodeId)->orderBy('sort_order')->orderBy('created_at')->get();
    }

    /** Follow the edge whose condition_value == $branchKey, else the default edge; none → session completes. */
    private function advanceToBranch(string $sessionId, Collection $edges, string $branchKey, Conversation $conversation): void
    {
        $edge = $edges->first(fn (BotEdge $e) => $e->condition_value === $branchKey)
            ?? $edges->first(fn (BotEdge $e) => in_array($e->condition_value, [null, '', 'default'], true));

        if (! $edge) {
            $this->completeSession($sessionId, $conversation);

            return;
        }
        $next = BotNode::find($edge->target_node_id);
        if (! $next) {
            return;
        }
        ConversationBotSession::whereKey($sessionId)->update(['current_node_id' => $next->id, 'fallback_count' => 0]);
        ConversationBotSession::whereKey($sessionId)->increment('step_count');
        $this->executeNode($sessionId, $next, $conversation);
    }

    private function advanceToNext(?ConversationBotSession $session, BotNode $current, Conversation $conversation): void
    {
        if (! $session) {
            return;
        }
        $edge = $this->edgesFrom($current->id)->first();
        if (! $edge) {
            $this->completeSession($session->id, $conversation);

            return;
        }
        $next = BotNode::find($edge->target_node_id);
        if (! $next) {
            ConversationBotSession::whereKey($session->id)->update(['status' => ConversationBotSession::ERROR]);
            $this->setBotActive($conversation, false);

            return;
        }
        ConversationBotSession::whereKey($session->id)->update(['current_node_id' => $next->id, 'fallback_count' => 0]);
        ConversationBotSession::whereKey($session->id)->increment('step_count');
        $this->executeNode($session->id, $next, $conversation);
    }

    private function completeSession(string $sessionId, Conversation $conversation): void
    {
        $session = ConversationBotSession::find($sessionId);
        ConversationBotSession::whereKey($sessionId)->update(['status' => ConversationBotSession::COMPLETED, 'completed_at' => now()]);
        $this->setBotActive($conversation, false);
        $this->recordEnded($conversation, $session?->flow_id);
    }

    /** Stop after a failed send: mark the session errored and drop the chat to the team inbox. */
    private function haltFlow(string $sessionId, Conversation $conversation, string $nodeId, string $reason): void
    {
        $session = ConversationBotSession::find($sessionId);
        ConversationBotSession::whereKey($sessionId)->update(['status' => ConversationBotSession::ERROR]);
        $this->setBotActive($conversation, false);
        $this->recordEnded($conversation, $session?->flow_id);
        Log::error('[bot.engine] flow halted', ['session_id' => $sessionId, 'conversation_id' => $conversation->id, 'node_id' => $nodeId, 'reason' => $reason]);
    }

    // =====================================================================================
    // Helpers
    // =====================================================================================

    private function succeeded(?Message $message): bool
    {
        return $message !== null && $message->status !== 'failed';
    }

    private function setBotActive(Conversation $conversation, bool $active): void
    {
        Conversation::withoutGlobalScope('business')->whereKey($conversation->id)->update(['is_bot_active' => $active]);
        $conversation->is_bot_active = $active;
    }

    private function recordEnded(Conversation $conversation, ?string $flowId): void
    {
        $session = ConversationBotSession::where('conversation_id', $conversation->id)->first(['status', 'step_count']);
        $this->closeRuns($conversation, $session && ! $session->isLive() ? $session->status : BotFlowRun::REPLACED, $session?->step_count);
        $this->messages->recordActivity($conversation, ['event' => 'ended', 'bot' => $this->flowName($flowId), 'rule' => null]);
    }

    private function closeRuns(Conversation $conversation, string $status, ?int $steps = null): void
    {
        $steps ??= ConversationBotSession::where('conversation_id', $conversation->id)->value('step_count');
        BotFlowRun::where('conversation_id', $conversation->id)->whereNull('ended_at')
            ->update(['status' => $status, 'step_count' => (int) $steps, 'ended_at' => now()]);
    }

    private function flowName(?string $flowId): ?string
    {
        return $flowId ? BotFlow::withoutGlobalScope('business')->whereKey($flowId)->value('name') : null;
    }

    private function contactAttributes(Conversation $conversation): array
    {
        return BotText::contactAttributes(Contact::find($conversation->contact_id));
    }

    private function upsertContactAttribute(Conversation $conversation, string $key, string $value): void
    {
        $contact = Contact::find($conversation->contact_id);
        if (! $contact) {
            return;
        }
        $attributes = (array) ($contact->attributes ?? []);
        $attributes[$key] = $value;
        $contact->forceFill(['attributes' => $attributes])->save();
    }

    /** The core-owned whatsapp_flows row (meta_flow_id, meta_entry_screen_id, name), if present. */
    private function whatsappFlowRecord(?string $id, string $businessId): ?object
    {
        if (! $id || ! Schema::hasTable('whatsapp_flows')) {
            return null;
        }

        return DB::table('whatsapp_flows')->where('id', $id)->where('business_id', $businessId)->first();
    }

    /** @return array<int, array{sys_filename: string, type: string, name: ?string}> */
    private function nodeMediaList(BotNode $node): array
    {
        $typeOf = fn ($t) => in_array($t, ['image', 'video', 'document'], true) ? $t : ($t === 'audio' ? 'document' : null);
        $list = [];
        if (is_array($node->media_items) && $node->media_items) {
            foreach ($node->media_items as $m) {
                $type = $typeOf($m['media_type'] ?? null);
                if (! empty($m['sys_filename']) && $type) {
                    $list[] = ['sys_filename' => $m['sys_filename'], 'type' => $type, 'name' => $m['filename'] ?? null];
                }
            }
        } elseif ($node->bot_media_id && ($media = $node->media) && ($type = $typeOf($media->media_type))) {
            $list[] = ['sys_filename' => $media->sys_filename, 'type' => $type, 'name' => $media->filename];
        }

        return $list;
    }

    private function readOptionPage(array $variables, string $listKey): int
    {
        return max((int) (WebhookRequestBuilder::resolveCi($variables, WebhookRequestBuilder::optionsPageVariableKey($listKey)) ?? 0), 0);
    }

    /** The current page of a webhook option list, labels capped as the payload will cap them. */
    private function webhookListOptions(BotNode $node, array $variables): array
    {
        $listKey = trim((string) $node->save_variable);
        if ($listKey === '') {
            return [];
        }
        $page = WebhookRequestBuilder::optionPage(WebhookRequestBuilder::readOptionPairs($variables, $listKey), $this->readOptionPage($variables, $listKey));

        return array_map(fn ($o) => ['label' => BotMessageService::capOptionTitle($o['label'], count($page)), 'value' => $o['value']], $page);
    }

    /** The options a question offers right now (also used by the dry run). */
    public function questionChoices(BotNode $node, array $variables, Conversation $conversation): array
    {
        $static = array_values(array_filter($node->choices ?? [], fn ($c) => is_string($c) && trim($c) !== ''));
        $inputType = strtolower((string) $node->input_type);
        $source = strtolower((string) ($node->choice_source ?? 'manual'));

        if ($inputType === 'date') {
            $tz = Business::find($conversation->business_id)?->timezone ?: 'Asia/Kolkata';
            $days = min(max((int) ($node->days_ahead ?? 7), 1), 30);
            $labels = [];
            for ($i = 0; $i < $days; $i++) {
                $labels[] = now()->timezone($tz)->addDays($i)->format('D, d M');
            }
            if ($source === 'date') {
                $start = ((int) ($variables['__date_page'] ?? 0)) * self::DATE_PAGE_SIZE;
                $page = array_slice($labels, $start, self::DATE_PAGE_SIZE);
                if ($start + self::DATE_PAGE_SIZE < count($labels)) {
                    $page[] = self::VIEW_MORE_DATES;
                }

                return $page;
            }

            return $labels;
        }

        return match ($source) {
            'webhook_list' => array_column($this->webhookListOptions($node, $variables), 'label'),
            'time_slot' => $static ?: ['09:00 AM', '10:00 AM', '11:00 AM', '02:00 PM', '03:00 PM'],
            default => $static,
        };
    }

    /** "Mon, 08 Dec" / "2026-12-08" → Y-m-d (rolls to next year when the date is >30 days past). */
    private function parseDateChoiceLabel(string $value): ?string
    {
        $raw = trim($value);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }
        $day = $month = null;
        foreach (preg_split('/\s+/', str_replace(',', ' ', $raw), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (ctype_digit($token) && (int) $token >= 1 && (int) $token <= 31) {
                $day = str_pad((string) (int) $token, 2, '0', STR_PAD_LEFT);
            } elseif (isset(self::MONTHS[strtolower(substr($token, 0, 3))])) {
                $month = self::MONTHS[strtolower(substr($token, 0, 3))];
            }
        }
        if ($day && $month) {
            $year = (int) now()->utc()->format('Y');
            $candidate = Carbon::createFromFormat('Y-m-d', "{$year}-{$month}-{$day}", 'UTC');
            if ($candidate && now()->utc()->diffInDays($candidate, false) < -30) {
                $year++;
            }

            return "{$year}-{$month}-{$day}";
        }
        try {
            return Carbon::parse($raw)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /** "2 pm" / "14:30" / "9.15" → H:i. */
    private function normalizeTimeInput(string $value): ?string
    {
        $raw = trim(preg_replace('/\s+/', ' ', str_replace('.', '', strtolower(trim($value)))));
        if (preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)$/', $raw, $m)) {
            $hour = (int) $m[1];
            $minute = (int) ($m[2] ?? 0);
            if ($m[3] === 'pm' && $hour < 12) {
                $hour += 12;
            }
            if ($m[3] === 'am' && $hour === 12) {
                $hour = 0;
            }

            return $hour < 24 && $minute < 60 ? sprintf('%02d:%02d', $hour, $minute) : null;
        }
        if (preg_match('/^(\d{1,2})[:\-.](\d{2})$/', trim($value), $m)) {
            return (int) $m[1] < 24 && (int) $m[2] < 60 ? sprintf('%02d:%02d', (int) $m[1], (int) $m[2]) : null;
        }

        return null;
    }
}
