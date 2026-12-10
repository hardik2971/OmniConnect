<?php

namespace App\Services\AI;

use App\Models\AiAgentKnowledge;
use App\Models\Business;
use App\Models\KnowledgeBaseEntry;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Bot\BotEngine;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Notifications\NotificationService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Knowledge-grounded AI agent (reference: ai-agent.service). Answers from the business's
 * knowledge document (context-stuffed into the system prompt) via ClaudeClient. Powers the
 * playground (ask), the live inbox auto-reply (AI mode = conversations.ai_agent_active),
 * the manual "Trigger AI agent" action and the "Suggest reply" draft.
 *
 * Deviation from the reference: the knowledge document is stored once per BUSINESS (users
 * can belong to several businesses), so the playground and the live agent share it.
 */
class AiAgentService
{
    public const MAX_KNOWLEDGE_CHARS = 200000;
    /** Knowledge-base entries stuffed into the prompt: total and per-entry caps (characters). */
    public const MAX_KB_CHARS = 24000;
    public const MAX_KB_ENTRY_CHARS = 2000;
    public const MAX_QUESTION_CHARS = 2000;
    public const MAX_HISTORY_TURNS = 8;
    public const ANSWER_MAX_TOKENS = 1024;
    public const AI_REPLY_HISTORY_MESSAGES = self::MAX_HISTORY_TURNS * 2;
    public const FALLBACK_ANSWER = "I couldn't generate an answer just now. Please try rephrasing.";

    /** "Talk to a human" intents — these end AI mode and drop the chat to the team inbox. */
    private const HUMAN_HANDOFF_PATTERNS = [
        '/\bhuman\b/i',
        '/real person/i',
        '/talk to (a |an )?(someone|person|human|agent|representative|rep)\b/i',
        '/speak (to|with) (a |an )?(someone|person|human|agent|representative)\b/i',
        '/customer (care|support|service)/i',
        '/\b(agent|representative)\b/i',
    ];

    public static function isConfigured(): bool
    {
        return app(ClaudeClient::class)->isConfigured();
    }

    // ─── Knowledge document ─────────────────────────────────────────────────

    /** @return array{file_name: ?string, content: string, updated_at: mixed}|null */
    public function getKnowledge(): ?array
    {
        $row = AiAgentKnowledge::query()->first();

        return $row ? self::knowledgeShape($row) : null;
    }

    public function saveKnowledge(?User $user, string $content, ?string $fileName): array
    {
        $trimmed = mb_substr($content, 0, self::MAX_KNOWLEDGE_CHARS);
        $row = AiAgentKnowledge::query()->first() ?? new AiAgentKnowledge(['created_by' => $user?->id]);
        $row->fill(['content' => $trimmed, 'file_name' => $fileName ?? $row->file_name])->save();
        Log::info('[AiAgent] Saved knowledge', ['business_id' => Tenant::id(), 'chars' => mb_strlen($trimmed)]);

        return self::knowledgeShape($row->fresh());
    }

    public function deleteKnowledge(): bool
    {
        return AiAgentKnowledge::query()->delete() > 0;
    }

    private static function knowledgeShape(AiAgentKnowledge $row): array
    {
        return ['file_name' => $row->file_name, 'content' => $row->content, 'updated_at' => $row->updated_at?->toIso8601String()];
    }

    /** Active knowledge-base entries the agent reads (all of the business's knowledge bases). */
    public function activeEntryCount(): int
    {
        return KnowledgeBaseEntry::query()->where('is_active', true)->count();
    }

    /**
     * Everything the agent answers from: the free-form notes plus the active knowledge-base
     * entries (newest first, each capped at MAX_KB_ENTRY_CHARS, MAX_KB_CHARS in total).
     * Null when there is nothing to ground an answer on.
     */
    public function knowledgeContext(): ?string
    {
        $parts = [];
        $doc = trim((string) ($this->getKnowledge()['content'] ?? ''));
        if ($doc !== '') {
            $parts[] = $doc;
        }

        $entries = KnowledgeBaseEntry::query()
            ->where('knowledge_base_entries.is_active', true)
            ->leftJoin('knowledge_bases', 'knowledge_bases.id', '=', 'knowledge_base_entries.knowledge_base_id')
            ->leftJoin('knowledge_base_categories', 'knowledge_base_categories.id', '=', 'knowledge_base_entries.category_id')
            ->orderByDesc('knowledge_base_entries.updated_at')
            ->limit(500)
            ->get(['knowledge_base_entries.title', 'knowledge_base_entries.content', 'knowledge_bases.name as kb_name', 'knowledge_base_categories.name as category_name']);

        $blocks = [];
        $used = 0;
        foreach ($entries as $e) {
            $answer = trim((string) $e->content);
            if ($answer === '') {
                continue;
            }
            $topic = implode(' / ', array_filter([trim((string) $e->kb_name), trim((string) $e->category_name)]));
            $question = trim((string) $e->title);
            $block = ($topic !== '' ? "[{$topic}]\n" : '')
                .($question !== '' ? "Q: {$question}\nA: " : '')
                .mb_substr($answer, 0, self::MAX_KB_ENTRY_CHARS);
            if ($used + mb_strlen($block) > self::MAX_KB_CHARS) {
                break;
            }
            $blocks[] = $block;
            $used += mb_strlen($block) + 2;
        }
        if ($blocks) {
            $parts[] = "KNOWLEDGE BASE ENTRIES:\n\n".implode("\n\n", $blocks);
        }

        return $parts ? implode("\n\n", $parts) : null;
    }

    // ─── Question answering ─────────────────────────────────────────────────

    /** Playground answer. @return array{hasKnowledge: bool, answer: string} */
    public function ask(string $question, array $history = []): array
    {
        $q = mb_substr(trim($question), 0, self::MAX_QUESTION_CHARS);
        $knowledge = $this->knowledgeContext();
        if ($knowledge === null) {
            return ['hasKnowledge' => false, 'answer' => ''];
        }
        $answer = $this->generateAnswer($knowledge, $q, $history, 'standard');

        return ['hasKnowledge' => true, 'answer' => $answer !== '' ? $answer : self::FALLBACK_ANSWER];
    }

    /**
     * Build system (instructions + overview) + recent turns + question and call Claude.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     */
    private function generateAnswer(string $knowledge, string $question, array $history, string $format): string
    {
        $turns = collect($history)
            ->filter(fn ($t) => is_array($t) && in_array($t['role'] ?? null, ['user', 'assistant'], true) && is_string($t['content'] ?? null) && trim($t['content']) !== '')
            ->slice(-self::MAX_HISTORY_TURNS)
            ->map(fn ($t) => ['role' => $t['role'], 'content' => mb_substr($t['content'], 0, self::MAX_QUESTION_CHARS)])
            ->values()
            ->all();
        $turns[] = ['role' => 'user', 'content' => $question];

        $system = AiAgentPrompts::system($format)."\n\nOVERVIEW:\n\"\"\"\n{$knowledge}\n\"\"\"";
        $raw = trim(app(ClaudeClient::class)->complete($system, self::alternate($turns), self::ANSWER_MAX_TOKENS));

        return $format === 'whatsapp' ? self::toWhatsappMarkdown($raw) : $raw;
    }

    /** Anthropic needs user-first, strictly alternating turns: merge runs, drop leading assistant turns. */
    private static function alternate(array $turns): array
    {
        $out = [];
        foreach ($turns as $t) {
            if (! $out && $t['role'] !== 'user') {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['role'] === $t['role']) {
                $out[$last]['content'] .= "\n\n".$t['content'];
            } else {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** Convert Markdown bold the model may still emit into WhatsApp syntax. */
    private static function toWhatsappMarkdown(string $text): string
    {
        return preg_replace(['/\*\*([\s\S]+?)\*\*/u', '/__([\s\S]+?)__/u'], ['*$1*', '*$1*'], $text);
    }

    // ─── Live AI agent (team-inbox auto-reply) ──────────────────────────────

    /**
     * Inbound hook: when the conversation is in AI mode, hand off on a "talk to a human"
     * request or auto-reply. True = the AI owns this message (caller skips the rule pipeline).
     */
    public function handleInbound(Message $message): bool
    {
        return Tenant::run($message->business_id, function () use ($message) {
            $conversation = Conversation::query()->find($message->conversation_id);
            if (! $conversation || ! $conversation->ai_agent_active) {
                return false;
            }
            $body = trim((string) $message->text);
            // Non-text message: the agent owns the chat but can't act on it.
            if ($message->type !== 'text' || $body === '') {
                return true;
            }
            if (self::isHumanHandoffRequest($body)) {
                $this->deactivate($conversation);
                Log::info('[AiAgent] customer requested a human — AI mode off', ['conversation_id' => $conversation->id]);

                return true;
            }
            // Out of AI replies: end AI mode so the team and the rules take over instead of leaving the customer unanswered.
            if (! $this->canReply($conversation)) {
                $this->deactivate($conversation);

                return false;
            }
            $this->runReply($conversation);

            return true;
        });
    }

    /** Flip a conversation into AI-agent mode (ends any deterministic bot session first). */
    public function activate(Conversation $c): void
    {
        try {
            app(BotEngine::class)->endActiveSession($c, 'completed');
        } catch (\Throwable $e) {
            Log::warning('[AiAgent] could not end bot session', ['conversation_id' => $c->id, 'error' => $e->getMessage()]);
        }
        $c->forceFill(['ai_agent_active' => true, 'is_bot_active' => false])->save();
    }

    /** Turn AI-agent mode off (customer asked for a human, or a route-chat handoff). */
    public function deactivate(Conversation $c): void
    {
        if ($c->ai_agent_active) {
            $c->forceFill(['ai_agent_active' => false])->save();
        }
    }

    /**
     * Rule action "start-ai-agent": answer the triggering message and turn AI mode on. Returns
     * false (and does NOT activate) when unconfigured, without knowledge or out of AI replies, so a
     * rule never strands a conversation in a dead AI mode.
     */
    public function activateAndReply(Conversation $c): bool
    {
        if (! $this->canReply($c) || ! $this->runReply($c)) {
            return false;
        }
        $this->activate($c);
        Log::info('[AiAgent] activated for conversation', ['conversation_id' => $c->id]);

        return true;
    }

    /** Manual inbox trigger: send a knowledge-grounded greeting and turn on AI mode. */
    public function startManually(Conversation $c): void
    {
        if (! self::isConfigured()) {
            throw new AiAgentException('The AI agent is not configured.', 501);
        }
        $knowledge = $this->knowledgeContext();
        if ($knowledge === null) {
            throw new AiAgentException('Add knowledge base entries or AI agent notes before starting the AI agent.', 422);
        }
        app(EntitlementService::class)->enforceLimit($c->business_id, 'ai_replies_per_month', 1,
            "You've used all {limit} AI replies included in your plan this month.");
        if (! $this->withLock($c, function () use ($c, $knowledge) {
            $greeting = $this->generateAnswer($knowledge, AiAgentPrompts::GREETING_INSTRUCTION, [], 'whatsapp');

            return $this->send($c, $greeting !== '' ? $greeting : 'Hello! How can I help you today?');
        })) {
            throw new AiAgentException('Could not send the AI greeting. Please try again.', 502);
        }
        $this->activate($c);
    }

    /** Draft (do not send) a reply for the latest inbound message. */
    public function suggestReply(Conversation $c): array
    {
        if (! self::isConfigured()) {
            return ['available' => false, 'hasKnowledge' => false, 'suggestion' => ''];
        }
        $knowledge = $this->knowledgeContext();
        if ($knowledge === null) {
            return ['available' => true, 'hasKnowledge' => false, 'suggestion' => ''];
        }
        $context = $this->conversationContext($c);
        $suggestion = $this->generateAnswer(
            $knowledge,
            $context['question'] ?? AiAgentPrompts::GREETING_INSTRUCTION,
            $context['history'] ?? [],
            'whatsapp',
        );

        return ['available' => true, 'hasKnowledge' => true, 'suggestion' => $suggestion];
    }

    /** Generate and send a reply to the latest inbound text message. True if sent. */
    private function runReply(Conversation $c): bool
    {
        if (! self::isConfigured()) {
            return false;
        }
        $knowledge = $this->knowledgeContext();
        if ($knowledge === null) {
            Log::info('[AiAgent] no knowledge — live reply skipped', ['conversation_id' => $c->id]);

            return false;
        }
        $context = $this->conversationContext($c);
        if (! $context) {
            return false;
        }

        return $this->withLock($c, function () use ($c, $knowledge, $context) {
            try {
                $answer = $this->generateAnswer($knowledge, $context['question'], $context['history'], 'whatsapp');

                return $this->send($c, $answer !== '' ? $answer : self::FALLBACK_ANSWER);
            } catch (\Throwable $e) {
                Log::warning('[AiAgent] live reply failed', ['conversation_id' => $c->id, 'error' => $e->getMessage()]);

                return false;
            }
        });
    }

    /** Is there a reply left in the plan's monthly allowance? Tells the owner the first time there isn't. */
    private function canReply(Conversation $c): bool
    {
        $check = app(EntitlementService::class)->checkLimit($c->business_id, 'ai_replies_per_month');
        if ($check['allowed']) {
            return true;
        }
        Log::info('[AiAgent] reply blocked by the plan', ['conversation_id' => $c->id, 'reason' => $check['reason']]);
        if ($check['reason'] === 'plan_limit_reached') {
            $this->notifyLimitReached($c->business_id, (int) $check['limit']);
        }

        return false;
    }

    /** One notification per business per month; never blocks message handling. */
    private function notifyLimitReached(string $businessId, int $limit): void
    {
        try {
            $owner = Business::query()->find($businessId)?->owner_user_id;
            if ($owner && Cache::add('ai-reply-limit-notified:'.$businessId.':'.now()->format('Y-m'), true, now()->endOfMonth())) {
                app(NotificationService::class)->notify($businessId, [$owner], 'system', 'AI reply limit reached',
                    "Your AI agent has used all {$limit} replies included this month. New messages now go to your team.", ['link' => '/inbox']);
            }
        } catch (\Throwable $e) {
            Log::warning('[AiAgent] limit notification failed', ['business_id' => $businessId, 'error' => $e->getMessage()]);
        }
    }

    /** Guards against two parallel replies when a customer fires off messages seconds apart. */
    private function withLock(Conversation $c, callable $fn): bool
    {
        $lock = Cache::lock('ai-agent-reply:'.$c->id, 120);
        if (! $lock->get()) {
            Log::info('[AiAgent] reply already in flight — skipping', ['conversation_id' => $c->id]);

            return false;
        }
        try {
            return (bool) $fn();
        } finally {
            $lock->release();
        }
    }

    private function send(Conversation $c, string $text): bool
    {
        $message = app(OutboundMessageService::class)->sendText($c, $text, null, 'ai');

        return $message->status !== 'failed';
    }

    /**
     * Latest inbound text message (the question) + the prior text turns (history).
     *
     * @return array{question: string, history: array}|null
     */
    private function conversationContext(Conversation $c): ?array
    {
        $rows = Message::query()
            ->where('conversation_id', $c->id)
            ->where('type', 'text')
            ->whereNotNull('text')
            ->orderByDesc('created_at')
            ->limit(self::AI_REPLY_HISTORY_MESSAGES + 1)
            ->get(['direction', 'text', 'created_at'])
            ->reverse()
            ->values();

        $idx = null;
        for ($i = $rows->count() - 1; $i >= 0; $i--) {
            if ($rows[$i]->direction === 'inbound') {
                $idx = $i;
                break;
            }
        }
        if ($idx === null || trim((string) $rows[$idx]->text) === '') {
            return null;
        }
        $history = $rows->take($idx)->map(fn (Message $m) => [
            'role' => $m->direction === 'inbound' ? 'user' : 'assistant',
            'content' => mb_substr((string) $m->text, 0, self::MAX_QUESTION_CHARS),
        ])->all();

        return ['question' => trim((string) $rows[$idx]->text), 'history' => $history];
    }

    public static function isHumanHandoffRequest(string $text): bool
    {
        $t = trim($text);
        if ($t === '') {
            return false;
        }
        foreach (self::HUMAN_HANDOFF_PATTERNS as $re) {
            if (preg_match($re, $t)) {
                return true;
            }
        }

        return false;
    }
}
