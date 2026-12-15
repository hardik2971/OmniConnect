<?php

namespace App\Services\Rules;

use App\Events\Domain\ConversationAssigned;
use App\Models\AutomationRule;
use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Services\AI\AiAgentService;
use App\Services\Bot\BotEngine;
use App\Services\Channels\ChannelSender;
use App\Services\Connectors\GoogleSheetsService;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Notifications\NotificationService;
use App\Services\Payments\CreemPaymentRequestService;
use App\Services\Payments\RazorpayPaymentRequestService;
use App\Services\Sequences\SequenceEngine;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The automation rule engine (reference: rule-engine.service). Evaluates active rules for
 * inbound messages, customer-unresponsive follow-ups, contact-attribute changes and received
 * payments, and executes their action. Methods taking models expect the tenant context to be
 * set; the entry points that take a $businessId set it themselves.
 */
class RuleEngine
{
    public function __construct(
        private readonly RuleFilter $filter,
        private readonly AutomationUsageService $usage,
    ) {}

    // ─── Inbound messages ────────────────────────────────────────────────────

    /** Plain text the rules match on: the body, or the tapped button/list title, or a caption. */
    public static function messageText(Message $message): string
    {
        $text = trim((string) $message->text);
        if ($text !== '') {
            return $text;
        }
        $p = is_array($message->payload) ? $message->payload : [];
        foreach ([
            'interactive.button_reply.title', 'interactive.list_reply.title', 'button_reply.title',
            'list_reply.title', 'button.text', 'caption', 'text',
        ] as $path) {
            $v = data_get($p, $path);
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }

        return '';
    }

    /**
     * Start-chatbot rules run before an active bot session so a keyword can switch flows.
     * Returns true when a rule started a bot flow.
     */
    public function runStartChatbotRulesForInbound(Message $message): bool
    {
        return $this->runInbound($message, ['only_start_chatbot' => true])['started_bot'];
    }

    /** Every other active new-message rule. @return array{started_bot: bool, rule_executed: bool} */
    public function runRulesForInbound(Message $message): array
    {
        return $this->runInbound($message, ['exclude_start_chatbot' => true]);
    }

    /** @return array{started_bot: bool, rule_executed: bool} */
    private function runInbound(Message $message, array $options): array
    {
        $result = ['started_bot' => false, 'rule_executed' => false];
        $businessId = $message->business_id;

        $conversation = Conversation::query()->find($message->conversation_id);
        $contact = $conversation ? Contact::query()->find($conversation->contact_id) : null;
        if (! $conversation || ! $contact) {
            return $result;
        }

        $rules = $this->loadActiveRules(AutomationRule::TRIGGER_NEW_MESSAGE);
        if ($rules->isEmpty()) {
            return $result;
        }

        // Stop firing automations once the plan's monthly trigger cap is hit.
        if ($this->usage->isLimitReached($businessId)) {
            Log::warning('[rule-engine] monthly automation-trigger limit reached — skipping inbound rules', ['business_id' => $businessId]);

            return $result;
        }

        // Rules conditioned on "no keyword rules matched" (the built-ins) evaluate last.
        [$deferred, $primary] = $rules->partition(fn (AutomationRule $r) => RuleFilter::hasConditionType($r->filter_conditions, RuleFilter::CONDITION_NO_KEYWORD_MATCH));
        $ctx = ['keywordRuleMatched' => false];

        $body = self::messageText($message);
        $type = $message->type;

        // While a chatbot is mid-conversation only a typed keyword may switch flows.
        $botIsLive = ! empty($options['only_start_chatbot']) && $this->botHasActiveSession($conversation);
        $isOptionReply = in_array($type, ['interactive', 'button'], true);

        foreach ($primary->concat($deferred) as $rule) {
            $isStartChatbot = $rule->action_type === AutomationRule::ACTION_START_CHATBOT;
            if (! empty($options['only_start_chatbot']) && ! $isStartChatbot) {
                continue;
            }
            if ($botIsLive && ($isOptionReply || ! RuleFilter::keysOnMessageText($rule->filter_conditions))) {
                continue;
            }
            if (! empty($options['exclude_start_chatbot']) && $isStartChatbot) {
                continue;
            }

            if (! $this->filter->matches($rule->filter_conditions, $body, $conversation, $contact, $type, $ctx)) {
                continue;
            }

            // A matching rule that keys on the message text counts as a keyword match,
            // which keeps the deferred welcome/OOO rules quiet for this message.
            if (RuleFilter::hasConditionType($rule->filter_conditions, RuleFilter::CONDITION_INCOMING_MESSAGE)) {
                $ctx['keywordRuleMatched'] = true;
            }

            try {
                $succeeded = $this->executeRuleAction($rule, $conversation, $contact, null, $message);
                $this->markExecuted($rule);
                $result['rule_executed'] = true;
                $conversation->refresh();

                if ($isStartChatbot && $succeeded) {
                    $result['started_bot'] = true;
                    break;
                }
            } catch (\Throwable $e) {
                Log::error('[rule-engine] rule execution failed', ['rule_id' => $rule->id, 'error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    // ─── Customer unresponsive / attribute / payment triggers ───────────────

    public function executeUnresponsiveRule(AutomationRule $rule, Conversation $conversation, Contact $contact): bool
    {
        if ($this->usage->isLimitReached($rule->business_id)) {
            Log::warning('[rule-engine] automation-trigger limit reached — skipping unresponsive rule', ['rule_id' => $rule->id]);

            return false;
        }
        $delivered = $this->executeRuleAction($rule, $conversation, $contact);
        $this->markExecuted($rule);

        return $delivered;
    }

    /** Fire active attribute-added / attribute-changed rules for a contact's changed attribute key. */
    public function runForAttributeTrigger(string $businessId, string $contactId, string $triggerType, ?string $attributeKeyId): void
    {
        if (! $attributeKeyId || ! in_array($triggerType, AutomationRule::ATTRIBUTE_TRIGGER_TYPES, true)) {
            return;
        }

        Tenant::run($businessId, function () use ($businessId, $contactId, $triggerType, $attributeKeyId) {
            $rules = $this->loadActiveRules($triggerType)->where('attribute_key_id', $attributeKeyId)->values();
            $this->runNonMessageRules($businessId, $rules, $contactId, null, null, 'attribute');
        });
    }

    /**
     * Fire active payment-received rules. $variables ({{amount}}, {{currency}}, {{payment_id}},
     * {{description}}) are rendered into outgoing text.
     */
    public function runForPaymentReceived(string $businessId, string $contactId, ?string $conversationId, array $variables): void
    {
        Tenant::run($businessId, function () use ($businessId, $contactId, $conversationId, $variables) {
            $rules = $this->loadActiveRules(AutomationRule::TRIGGER_PAYMENT_RECEIVED);
            $vars = array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $variables);
            $this->runNonMessageRules($businessId, $rules, $contactId, $conversationId, $vars, 'payment');
        });
    }

    private function runNonMessageRules(string $businessId, Collection $rules, string $contactId, ?string $conversationId, ?array $variables, string $label): void
    {
        if ($rules->isEmpty()) {
            return;
        }
        if ($this->usage->isLimitReached($businessId)) {
            Log::warning("[rule-engine] automation-trigger limit reached — skipping {$label} rules", ['business_id' => $businessId]);

            return;
        }
        $contact = Contact::query()->find($contactId);
        if (! $contact) {
            return;
        }
        $conversation = $conversationId ? Conversation::query()->find($conversationId) : null;
        $conversation ??= Conversation::query()->where('contact_id', $contactId)->orderByDesc('updated_at')->first();

        foreach ($rules as $rule) {
            try {
                if (! $this->filter->matchesNonMessageTrigger($rule->filter_conditions, $conversation, $contact)) {
                    continue;
                }
                if (! $conversation && $rule->action_type !== AutomationRule::ACTION_UPDATE_CONTACT_ATTRIBUTE) {
                    Log::info("[rule-engine] {$label} rule skipped — no conversation found", ['rule_id' => $rule->id, 'contact_id' => $contactId]);

                    continue;
                }
                $this->executeRuleAction($rule, $conversation, $contact, $variables);
                $this->markExecuted($rule);
            } catch (\Throwable $e) {
                Log::error("[rule-engine] {$label} rule execution failed", ['rule_id' => $rule->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @return Collection<int, AutomationRule> active rules of a trigger type, sorted by priority */
    private function loadActiveRules(string $triggerType): Collection
    {
        return AutomationRule::query()
            ->where('is_active', true)
            ->where('trigger_type', $triggerType)
            ->orderBy('created_at')
            ->get()
            ->sortBy(fn (AutomationRule $r) => $r->priority())
            ->values();
    }

    private function markExecuted(AutomationRule $rule): void
    {
        $rule->forceFill([
            'execution_count' => (int) $rule->execution_count + 1,
            'last_executed_at' => now(),
        ])->save();
        $this->usage->record($rule->business_id);
    }

    private function executeRuleAction(AutomationRule $rule, ?Conversation $conversation, Contact $contact, ?array $variables = null, ?Message $trigger = null): bool
    {
        // Keyword-action fan-out rules carry a technical name; agents see the one they typed.
        $name = trim((string) ($rule->filter_conditions['keyword_action_name'] ?? '')) ?: $rule->name;

        return $this->executeAction($rule->action_type, $rule->action_config ?? [], $conversation, $contact, [
            'attribute_key_id' => $rule->attribute_key_id,
            'log_id' => $rule->id,
            'rule_id' => $rule->id,
            'rule_name' => $name,
            'variables' => $variables,
            'message' => $trigger,
        ]);
    }

    // ─── Actions ─────────────────────────────────────────────────────────────

    /**
     * Execute one automation action by type + config, decoupled from a rule row. Shared with
     * template quick-reply button actions (same action_type/action_config shape). Expects the
     * tenant context of the contact's business to be active.
     *
     * @param  array{attribute_key_id?: ?string, log_id?: ?string, rule_id?: ?string, rule_name?: ?string, variables?: ?array, message?: ?Message}  $opts
     */
    public function executeAction(string $actionType, array $config, ?Conversation $conversation, Contact $contact, array $opts = []): bool
    {
        $logId = $opts['log_id'] ?? null;

        switch ($actionType) {
            case AutomationRule::ACTION_START_CHATBOT:
                $flowId = trim((string) ($config['flow_id'] ?? $config['flowId'] ?? $config['selectedBotId'] ?? $config['selected_bot_id'] ?? ''));
                if ($flowId === '' || ! $conversation) {
                    Log::warning('[rule-engine] start-chatbot missing flow_id/conversation', ['log_id' => $logId]);

                    return false;
                }
                // A human agent who took the chat over owns it until they hand it back.
                if ($conversation->assignee_id) {
                    Log::info('[rule-engine] start-chatbot skipped — chat is assigned to an agent', ['log_id' => $logId]);

                    return false;
                }

                return (bool) app(BotEngine::class)->startSession($conversation, $flowId, $opts['message'] ?? null);

            case AutomationRule::ACTION_START_AI_AGENT:
                return $conversation ? app(AiAgentService::class)->activateAndReply($conversation, $config['ai_chatbot_id'] ?? null) : false;

            case AutomationRule::ACTION_SEND_MESSAGE:
                return $this->actionSendMessage($config, $conversation, $contact, $opts);

            case AutomationRule::ACTION_SEND_TEMPLATE_MESSAGE:
                return $this->actionSendTemplate($config, $conversation, $contact, $opts);

            case AutomationRule::ACTION_SEND_PAYMENT_REQUEST:
            case AutomationRule::ACTION_SEND_CREEM_PAYMENT_REQUEST:
                return $this->actionPaymentRequest($actionType, $config, $conversation, $contact, $opts);

            case AutomationRule::ACTION_UPDATE_CONTACT_ATTRIBUTE:
                return $this->actionUpdateAttribute($config, $contact);

            case AutomationRule::ACTION_ROUTE_CHAT:
                return $this->actionRouteChat($config, $conversation, $logId);

            case AutomationRule::ACTION_START_SEQUENCE:
                $sequenceId = trim((string) ($config['sequence_id'] ?? $config['sequenceId'] ?? $config['selectedSequenceId'] ?? ''));
                if ($sequenceId === '' || ! $conversation) {
                    Log::warning('[rule-engine] start-sequence missing sequence_id/conversation', ['log_id' => $logId]);

                    return false;
                }
                app(SequenceEngine::class)->startRecipient($conversation->business_id, $conversation->id, $contact->id, $sequenceId, $logId);

                return true;

            case AutomationRule::ACTION_SEND_NOTIFICATION:
                return $this->actionNotify($config, $conversation, $contact, $opts);

            case AutomationRule::ACTION_SEND_CATALOG:
                $catalogId = trim((string) ($config['catalog_id'] ?? $config['selectedMaterialId'] ?? ''));
                if ($catalogId === '' || ! $conversation || ! Schema::hasTable('template_catalog')) {
                    return false;
                }
                $text = trim((string) DB::table('template_catalog')->where('id', $catalogId)->value('body'));

                return $text !== '' && $this->sendText($conversation, $text);

            case AutomationRule::ACTION_APPEND_GOOGLE_SHEET:
                return $this->actionAppendGoogleSheet($config, $contact, $opts);

            default:
                return false;
        }
    }

    /**
     * Append one row to a Google Sheet tab through the business's Google connection.
     * Config: { spreadsheet_id (id or URL), sheet_name, columns: [{ name, value }] } where each
     * value may use {{name}}, {{phone}}, {{message}}, contact attributes and trigger variables.
     */
    private function actionAppendGoogleSheet(array $config, Contact $contact, array $opts): bool
    {
        $spreadsheet = trim((string) ($config['spreadsheet_id'] ?? ''));
        $sheet = trim((string) ($config['sheet_name'] ?? ''));
        $columns = array_values(array_filter((array) ($config['columns'] ?? []), fn ($c) => is_array($c) && trim((string) ($c['name'] ?? '')) !== ''));
        if ($spreadsheet === '' || $sheet === '' || ! $columns) {
            Log::warning('[rule-engine] append-google-sheet not fully configured', ['log_id' => $opts['log_id'] ?? null]);

            return false;
        }
        $trigger = $opts['message'] ?? null;
        $variables = array_merge(
            ['message' => $trigger instanceof Message ? self::messageText($trigger) : '', 'date' => now()->toDateTimeString()],
            $opts['variables'] ?? [],
        );
        $headers = array_map(fn ($c) => trim((string) $c['name']), $columns);
        $row = array_map(fn ($c) => $this->render((string) ($c['value'] ?? ''), $contact, $variables), $columns);

        try {
            app(GoogleSheetsService::class)->appendValues($contact->business_id, $spreadsheet, $sheet, [$row], $headers);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[rule-engine] append-google-sheet failed', ['log_id' => $opts['log_id'] ?? null, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function actionSendMessage(array $config, ?Conversation $conversation, Contact $contact, array $opts): bool
    {
        if (! $conversation) {
            return false;
        }
        $messageType = strtolower(trim((string) ($config['messageType'] ?? 'text')));
        $textMaterialId = trim((string) ($config['text_material_id'] ?? $config['selectedMaterialId'] ?? ''));
        $mediaMaterialId = trim((string) ($config['media_material_id'] ?? $config['selectedMediaMaterialId'] ?? ''));
        $text = trim((string) ($config['text'] ?? $config['message'] ?? $config['body'] ?? ''));

        if ($messageType !== 'text' && $mediaMaterialId !== '') {
            $material = $this->material('media_materials', $mediaMaterialId);
            if ($material && ($sent = $this->sendMediaMaterial($conversation, $contact, $material, $messageType)) !== null) {
                return $sent;
            }
            Log::warning('[rule-engine] send-message: no media resolved', ['log_id' => $opts['log_id'] ?? null]);

            return false;
        }

        if ($text === '' && $textMaterialId !== '') {
            $text = trim((string) ($this->material('text_materials', $textMaterialId)->content ?? ''));
        }

        // Older rules saved media material ids under text_material_id.
        if ($text === '' && $messageType !== 'text' && $textMaterialId !== '') {
            $legacy = $this->material('media_materials', $textMaterialId);
            if ($legacy && ($sent = $this->sendMediaMaterial($conversation, $contact, $legacy, $messageType)) !== null) {
                return $sent;
            }
        }

        if ($text !== '') {
            return $this->sendText($conversation, $this->render($text, $contact, $opts['variables'] ?? null));
        }

        Log::warning('[rule-engine] send-message: no text resolved', ['log_id' => $opts['log_id'] ?? null]);

        return false;
    }

    private function actionSendTemplate(array $config, ?Conversation $conversation, Contact $contact, array $opts): bool
    {
        $templateId = trim((string) ($config['message_template_id'] ?? $config['template_id'] ?? $config['templateId'] ?? ''));
        if ($templateId === '' || ! $conversation || ! Str::isUuid($templateId)) {
            return false;
        }
        $template = MessageTemplate::query()->find($templateId);
        if (! $template) {
            return false;
        }
        $variables = array_merge($opts['variables'] ?? [], (array) ($config['template_variables'] ?? []));
        $components = self::templateComponents($template, $variables, fn (string $v) => $this->render($v, $contact, $opts['variables'] ?? []));

        $message = app(OutboundMessageService::class)->sendTemplate($conversation, $template, $components, null, 'bot');

        return $message->status !== 'failed';
    }

    /** Build Meta body components from { "1": "value" } (positional) or { name: value } (named) variables. */
    public static function templateComponents(MessageTemplate $template, array $variables, ?callable $render = null): array
    {
        $render ??= fn (string $v) => $v;
        $body = collect($template->components ?? [])->first(fn ($c) => strtoupper((string) ($c['type'] ?? '')) === 'BODY');
        preg_match_all('/\{\{\s*([\w.]+)\s*\}\}/', (string) ($body['text'] ?? ''), $m);
        $placeholders = array_values(array_unique($m[1] ?? []));
        if (! $placeholders) {
            return [];
        }
        $named = ($template->parameter_format ?? 'positional') === 'named';
        $parameters = [];
        foreach ($placeholders as $index => $key) {
            $value = $variables[$key] ?? $variables[(string) ($index + 1)] ?? '';
            $param = ['type' => 'text', 'text' => $render(is_scalar($value) ? (string) $value : '')];
            if ($named) {
                $param['parameter_name'] = $key;
            }
            $parameters[] = $param;
        }

        return [['type' => 'body', 'parameters' => $parameters]];
    }

    private function actionPaymentRequest(string $actionType, array $config, ?Conversation $conversation, Contact $contact, array $opts): bool
    {
        $amount = (float) ($config['amount'] ?? 0);
        if ($amount <= 0) {
            Log::warning("[rule-engine] {$actionType} missing amount", ['log_id' => $opts['log_id'] ?? null]);

            return false;
        }
        if (! $conversation) {
            return false;
        }
        if (! $conversation->isWindowOpen()) {
            Log::info("[rule-engine] {$actionType} skipped — outside the 24h window", ['conversation_id' => $conversation->id]);

            return false;
        }
        $message = trim((string) ($config['message'] ?? ''));
        $payload = array_merge($config, [
            'rule_id' => $opts['rule_id'] ?? null,
            'message' => $message !== '' ? $this->render($message, $contact, $opts['variables'] ?? null) : null,
        ]);
        $service = $actionType === AutomationRule::ACTION_SEND_CREEM_PAYMENT_REQUEST
            ? CreemPaymentRequestService::class
            : RazorpayPaymentRequestService::class;

        try {
            $request = app($service)->createForConversation($conversation, $payload, 'rule');

            return $request !== null && $request->getAttribute('status') !== 'failed';
        } catch (\Throwable $e) {
            Log::warning("[rule-engine] {$actionType} failed", ['log_id' => $opts['log_id'] ?? null, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function actionUpdateAttribute(array $config, Contact $contact): bool
    {
        $materialId = trim((string) ($config['attribute_material_id'] ?? $config['attributeMaterialId'] ?? $config['selectedMaterialId'] ?? ''));
        $updates = [];
        if ($materialId !== '') {
            $material = $this->material('contact_attribute_materials', $materialId);
            $items = $material ? json_decode((string) $material->attributes, true) : [];
            foreach ((is_array($items) ? $items : []) as $item) {
                $key = trim((string) ($item['attribute'] ?? ''));
                if ($key !== '') {
                    $updates[$key] = (string) ($item['value'] ?? '');
                }
            }
            if (! $updates) {
                return true;
            }
        } else {
            $key = trim((string) ($config['key'] ?? $config['attribute_key'] ?? ''));
            if ($key === '') {
                return false;
            }
            $updates[$key] = (string) ($config['value'] ?? '');
        }
        $current = $contact->getAttribute('attributes');
        $contact->forceFill(['attributes' => array_merge(is_array($current) ? $current : [], $updates)])->save();

        return true;
    }

    private function actionRouteChat(array $config, ?Conversation $conversation, ?string $logId): bool
    {
        if (! $conversation) {
            return false;
        }
        $assigneeId = trim((string) ($config['assignee_id'] ?? $config['user_id'] ?? $config['assigned_to'] ?? ''));
        $teamId = trim((string) ($config['team_id'] ?? ''));
        $userMaterialId = trim((string) ($config['user_assignment_material_id'] ?? ''));
        $teamMaterialId = trim((string) ($config['team_assignment_material_id'] ?? ''));

        if ($userMaterialId !== '') {
            $material = $this->material('user_assignment_materials', $userMaterialId);
            if (! $material) {
                Log::warning('[rule-engine] route-chat user material not found', ['log_id' => $logId]);

                return false;
            }
            $assigneeId = (string) $material->assigned_to;
        } elseif ($teamMaterialId !== '') {
            $material = $this->material('team_assignment_materials', $teamMaterialId);
            if (! $material) {
                Log::warning('[rule-engine] route-chat team material not found', ['log_id' => $logId]);

                return false;
            }
            $teamId = (string) $material->assigned_to;
        }
        if ($assigneeId === '' && $teamId === '') {
            Log::warning('[rule-engine] route-chat has no target', ['log_id' => $logId]);

            return false;
        }

        // Flag absent → override (legacy keyword-action path). The Rules page always sends it.
        $override = ! array_key_exists('override_existing_assignment', $config) || $config['override_existing_assignment'] === true;
        if (! $override) {
            if ($conversation->assignee_id || $conversation->team_id || $conversation->is_bot_active || $conversation->ai_agent_active) {
                return false;
            }
        } else {
            // A human takeover — stop the bot session and the AI agent first.
            try {
                app(BotEngine::class)->endActiveSession($conversation, 'handed_off');
            } catch (\Throwable $e) {
                Log::warning('[rule-engine] route-chat could not end the bot session', ['log_id' => $logId, 'error' => $e->getMessage()]);
            }
            app(AiAgentService::class)->deactivate($conversation);
            $conversation->refresh();
        }

        $attrs = ['is_bot_active' => false, 'assigned_at' => now()];
        if ($assigneeId !== '') {
            $attrs['assignee_id'] = $assigneeId; // user target keeps an existing team
        } else {
            $attrs['assignee_id'] = null;
            $attrs['team_id'] = $teamId;
        }
        $conversation->forceFill($attrs)->save();

        if (class_exists(ConversationAssigned::class)) {
            event(new ConversationAssigned($conversation));
        }

        return true;
    }

    private function actionNotify(array $config, ?Conversation $conversation, Contact $contact, array $opts): bool
    {
        $materialId = trim((string) ($config['notification_material_id'] ?? $config['selectedMaterialId'] ?? ''));
        $material = $materialId !== '' ? $this->material('notification_materials', $materialId) : null;
        if (! $material) {
            Log::warning('[rule-engine] send-notification material missing', ['log_id' => $opts['log_id'] ?? null]);

            return false;
        }
        $userIds = json_decode((string) $material->user_ids, true);
        $userIds = is_array($userIds) ? array_values(array_filter($userIds, 'is_string')) : [];
        if (! $userIds) {
            return false;
        }
        // Opt-in gate: alert only while nobody owns the chat yet.
        if (($config['only_if_unassigned'] ?? false) === true && $conversation && ($conversation->assignee_id || $conversation->team_id)) {
            return false;
        }
        $who = trim((string) $contact->name) ?: 'a contact';
        $ruleName = $opts['rule_name'] ?? null;
        $description = Str::limit($ruleName ? "The \"{$ruleName}\" automation was triggered by {$who}." : "An automation was triggered by {$who}.", 500);

        app(NotificationService::class)->notify($contact->business_id, $userIds, 'conversation', (string) $material->title, $description, array_filter([
            'conversation_id' => $conversation?->id,
            'contact_id' => $contact->id,
            'rule_id' => $opts['rule_id'] ?? null,
        ]));

        return true;
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function sendText(Conversation $conversation, string $text): bool
    {
        $message = app(OutboundMessageService::class)->sendText($conversation, $text, null, 'bot');

        return $message->status !== 'failed';
    }

    /**
     * Send a media material (image/video/document/sticker) through the Cloud API and persist
     * it in the thread. Returns null when the material can't be resolved to a sendable media.
     */
    private function sendMediaMaterial(Conversation $conversation, Contact $contact, object $material, string $fallbackType): ?bool
    {
        $type = strtolower((string) ($material->type ?? $fallbackType));
        if (! in_array($type, ['image', 'video', 'document', 'sticker'], true)) {
            return null;
        }
        $url = trim((string) ($material->url ?? ''));
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
        }
        $caption = $type !== 'sticker' ? ($material->title ?? null) : null;
        $filename = $type === 'document' ? ($material->title ?? null) : null;
        $business = Business::query()->find($conversation->business_id);

        $message = new Message([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'type' => $type,
            'text' => $caption,
            'payload' => ['link' => $url, 'caption' => $caption, 'filename' => $filename],
            'sender_type' => 'bot',
            'status' => 'pending',
        ]);
        $message->business_id = $conversation->business_id;

        try {
            $res = ! $conversation->isWhatsapp() ? app(ChannelSender::class)->deliver($conversation, $message) : app(WhatsAppCloudService::class)->sendMedia($business, (string) $contact->wa_id, $type, $url, $caption, $filename);
            $message->forceFill(['wamid' => $res['wamid'] ?? null, 'status' => 'sent', 'sent_at' => now()]);
        } catch (\Throwable $e) {
            $message->forceFill(['status' => 'failed', 'error_message' => Str::limit($e->getMessage(), 1000)]);
        }
        $message->save();
        $conversation->forceFill(['last_message_at' => now(), 'last_message_preview' => Str::limit('['.$type.'] '.($caption ?? ''), 250)])->save();

        return $message->status !== 'failed';
    }

    /** A row of a core reply-material table, scoped to the current business (null if missing). */
    private function material(string $table, string $id): ?object
    {
        if (! Str::isUuid($id) || ! Schema::hasTable($table)) {
            return null;
        }

        return DB::table($table)->where('id', $id)->where('business_id', Tenant::id())->first();
    }

    /** Render {{placeholders}} from contact fields and trigger variables; unknown ones stay as written. */
    private function render(string $text, Contact $contact, ?array $variables): string
    {
        $attrs = $contact->getAttribute('attributes');
        $values = array_merge(
            ['name' => (string) $contact->name, 'phone' => (string) $contact->wa_id],
            array_map(fn ($v) => is_scalar($v) ? (string) $v : '', is_array($attrs) ? $attrs : []),
            array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $variables ?? []),
        );

        return preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn ($m) => array_key_exists($m[1], $values) ? $values[$m[1]] : $m[0], $text);
    }

    private function botHasActiveSession(Conversation $conversation): bool
    {
        try {
            return (bool) app(BotEngine::class)->hasActiveSession($conversation);
        } catch (\Throwable) {
            return false;
        }
    }
}
