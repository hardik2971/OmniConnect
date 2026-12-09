<?php

namespace Tests\Feature\Growth\Automation;

use App\Models\KnowledgeBaseEntry;
use App\Services\AI\AiAgentService;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * AI features with the exact payloads the Customer Platform sends (template writer, campaign
 * compliance check, AI status, agent knowledge, playground, suggest reply) and the knowledge
 * base screens, plus the AI agent answering from the active knowledge-base entries.
 */
class AiKnowledgeBaseTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
    }

    public function test_status_reports_which_ai_features_are_configured(): void
    {
        config(['services.anthropic.key' => null, 'services.nvidia.api_key' => null]);
        $this->getJson('/api/v1/ai/status', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.image_configured', false)
            ->assertJsonPath('data.features.suggest_reply', false);

        config(['services.anthropic.key' => 'test-key']);
        $this->getJson('/api/v1/ai/status', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.features.campaign_copy', true);
    }

    public function test_template_writer_and_compliance_payloads_from_the_front(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        self::$claudeReply = '{"body": "Hi {{name}}, 20% off sneakers this weekend!", "footer": "Reply STOP to opt out"}';

        // template-editor.tsx → aiApi.campaignCopy
        $this->postJson('/api/v1/ai/campaign-copy', [
            'brief' => '20% off all sneakers this weekend', 'category' => 'MARKETING', 'tone' => 'friendly', 'language' => 'en_US',
        ], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.body', 'Hi {{name}}, 20% off sneakers this weekend!')
            ->assertJsonPath('data.footer', 'Reply STOP to opt out');

        // campaign-wizard.tsx → aiApi.complianceCheck
        self::$claudeReply = '{"compliant": false, "issues": [{"severity": "high", "message": "Remove the false urgency."}]}';
        $this->postJson('/api/v1/ai/compliance-check', ['body' => 'BUY NOW OR LOSE IT FOREVER', 'category' => 'MARKETING'], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.compliant', false)
            ->assertJsonPath('data.issues.0.severity', 'high')
            ->assertJsonPath('data.issues.0.message', 'Remove the false urgency.');
    }

    public function test_knowledge_base_screens_payloads_round_trip(): void
    {
        $kb = $this->postJson('/api/v1/knowledge-bases', ['name' => 'Shipping', 'description' => null], $this->authHeaders())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Shipping')
            ->assertJsonPath('data.entries_count', 0)
            ->assertJsonPath('data.active_entries_count', 0)
            ->json('data');

        $this->patchJson("/api/v1/knowledge-bases/{$kb['id']}", ['name' => 'Shipping & returns', 'description' => 'Delivery and refunds'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.name', 'Shipping & returns');

        $cat = $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/categories", ['name' => 'Delivery'], $this->authHeaders())
            ->assertCreated()->json('data');

        // knowledge-base-view.tsx entryBody(): question, answer, category_id, is_active
        $entry = $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/entries", [
            'question' => 'How long does delivery take?', 'answer' => '3-5 working days.', 'category_id' => $cat['id'], 'is_active' => true,
        ], $this->authHeaders())
            ->assertCreated()
            ->assertJsonPath('data.question', 'How long does delivery take?')
            ->assertJsonPath('data.answer', '3-5 working days.')
            ->assertJsonPath('data.is_active', true)
            ->json('data');

        $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/entries", [
            'question' => 'Do you ship abroad?', 'answer' => 'Only within India.', 'category_id' => null, 'is_active' => false,
        ], $this->authHeaders())->assertCreated()->assertJsonPath('data.is_active', false);

        $this->getJson("/api/v1/knowledge-bases/{$kb['id']}/entries?page=1&per_page=20&category_id={$cat['id']}", $this->authHeaders())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $entry['id']);

        $this->getJson('/api/v1/knowledge-bases?per_page=100', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.0.entries_count', 2)
            ->assertJsonPath('data.0.active_entries_count', 1)
            ->assertJsonPath('data.0.categories.0.name', 'Delivery');

        // Edit form + the "AI" switch in the entries table.
        $this->patchJson("/api/v1/knowledge-bases/entries/{$entry['id']}", [
            'question' => 'How long is delivery?', 'answer' => '2-4 working days.', 'category_id' => null, 'is_active' => true,
        ], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.question', 'How long is delivery?')->assertJsonPath('data.category_id', null);
        $this->patchJson("/api/v1/knowledge-bases/entries/{$entry['id']}", ['is_active' => false], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.answer', '2-4 working days.');
        $this->assertFalse($this->inTenant(fn () => KnowledgeBaseEntry::find($entry['id'])->is_active));

        $this->deleteJson("/api/v1/knowledge-bases/categories/{$cat['id']}", [], $this->authHeaders())->assertOk();
        $this->deleteJson("/api/v1/knowledge-bases/entries/{$entry['id']}", [], $this->authHeaders())->assertOk();
        $this->deleteJson("/api/v1/knowledge-bases/{$kb['id']}", [], $this->authHeaders())->assertOk();
    }

    public function test_agent_answers_from_active_knowledge_base_entries(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $kb = $this->postJson('/api/v1/knowledge-bases', ['name' => 'FAQ'], $this->authHeaders())->json('data');
        $cat = $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/categories", ['name' => 'Hours'], $this->authHeaders())->json('data');
        $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/entries", [
            'question' => 'When are you open?', 'answer' => 'We are open 9am to 6pm, Monday to Saturday.', 'category_id' => $cat['id'], 'is_active' => true,
        ], $this->authHeaders())->assertCreated();
        $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/entries", [
            'question' => 'Secret promo?', 'answer' => 'Retired promo code OLD50.', 'category_id' => null, 'is_active' => false,
        ], $this->authHeaders())->assertCreated();

        // No notes document at all: the KB entries alone ground the agent.
        $this->getJson('/api/v1/ai/agent/knowledge', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.knowledge', null)
            ->assertJsonPath('data.knowledge_base_entries', 1);

        // Playground (knowledge-base-view.tsx → aiApi.ask with history)
        self::$claudeReply = 'We are open 9am to 6pm.';
        $this->postJson('/api/v1/ai/agent/ask', [
            'question' => 'Are you open on Saturday?',
            'history' => [['role' => 'user', 'content' => 'Hi'], ['role' => 'assistant', 'content' => 'Hello! How can I help?']],
        ], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.hasKnowledge', true)
            ->assertJsonPath('data.answer', 'We are open 9am to 6pm.');
        $system = collect(self::$sent)->last(fn ($s) => $s[0] === 'claude.complete')[1];
        $this->assertStringContainsString('Q: When are you open?', $system);
        $this->assertStringContainsString('We are open 9am to 6pm, Monday to Saturday.', $system);
        $this->assertStringContainsString('[FAQ / Hours]', $system);
        $this->assertStringNotContainsString('OLD50', $system, 'inactive entries are ignored');

        // Notes + entries combine; suggest-reply (composer.tsx) reads `suggestion`.
        $this->putJson('/api/v1/ai/agent/knowledge', ['content' => 'We are a shoe store in Pune.'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.knowledge.content', 'We are a shoe store in Pune.');
        $msg = $this->makeInbound($this->makeContact(), 'Open on Sunday?');
        self::$claudeReply = 'Sorry, we are closed on Sundays.';
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $msg->conversation_id], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.hasKnowledge', true)
            ->assertJsonPath('data.suggestion', 'Sorry, we are closed on Sundays.');
        $system = collect(self::$sent)->last(fn ($s) => $s[0] === 'claude.complete')[1];
        $this->assertStringContainsString('We are a shoe store in Pune.', $system);
        $this->assertStringContainsString('Q: When are you open?', $system);
    }

    public function test_knowledge_base_context_is_size_limited(): void
    {
        $kb = $this->postJson('/api/v1/knowledge-bases', ['name' => 'Big'], $this->authHeaders())->json('data');
        for ($i = 0; $i < 30; $i++) {
            $this->postJson("/api/v1/knowledge-bases/{$kb['id']}/entries", [
                'question' => "Question {$i}", 'answer' => str_repeat("answer{$i} ", 500), 'category_id' => null, 'is_active' => true,
            ], $this->authHeaders())->assertCreated();
        }

        $context = $this->inTenant(fn () => app(AiAgentService::class)->knowledgeContext());
        $this->assertNotNull($context);
        $this->assertLessThanOrEqual(AiAgentService::MAX_KB_CHARS + 100, mb_strlen($context));
        $this->assertGreaterThan(5, substr_count($context, 'Q: Question'));
    }
}
