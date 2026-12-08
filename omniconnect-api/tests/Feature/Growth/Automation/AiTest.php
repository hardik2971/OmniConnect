<?php

namespace Tests\Feature\Growth\Automation;

use App\Models\Conversation;
use Tests\Feature\Growth\GrowthTestCase;

class AiTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
    }

    public function test_campaign_copy_uses_claude_and_returns_body_and_footer(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        self::$claudeReply = "```json\n{\"body\": \"Hi {{name}}, our *Diwali sale* is live. Shop now!\", \"footer\": \"Reply STOP to unsubscribe\"}\n```";

        $this->postJson('/api/v1/ai/campaign-copy', ['brief' => 'Diwali sale', 'tone' => 'friendly'], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.body', 'Hi {{name}}, our *Diwali sale* is live. Shop now!')
            ->assertJsonPath('data.footer', 'Reply STOP to unsubscribe');

        $call = collect(self::$sent)->firstWhere(0, 'claude.complete');
        $this->assertStringContainsString('Campaign brief: Diwali sale', $call[2][0]['content']);

        $this->postJson('/api/v1/ai/campaign-copy', [], $this->authHeaders())->assertStatus(422);
    }

    public function test_unconfigured_ai_returns_501_or_unavailable(): void
    {
        config(['services.anthropic.key' => null, 'services.nvidia.api_key' => null]);

        $this->postJson('/api/v1/ai/campaign-copy', ['brief' => 'x'], $this->authHeaders())->assertStatus(501)->assertJsonPath('success', false);
        $this->postJson('/api/v1/ai/generate-image', ['prompt' => 'a cat'], $this->authHeaders())->assertStatus(501);
        $this->postJson('/api/v1/ai/compliance-check', ['body' => 'hello'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.compliant', true);
        $this->postJson('/api/v1/ai/generate-flow', ['goal' => 'book'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.available', false);
        $this->postJson('/api/v1/ai/agent/ask', ['question' => 'hi'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.available', false);
    }

    public function test_compliance_check_and_flow_generation_are_sanitized(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        self::$claudeReply = '{"compliant": false, "issues": [{"severity": "HIGH", "message": "False urgency"}, {"message": ""}]}';
        $this->postJson('/api/v1/ai/compliance-check', ['body' => 'BUY NOW OR LOSE FOREVER'], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.compliant', false)
            ->assertJsonCount(1, 'data.issues')
            ->assertJsonPath('data.issues.0.severity', 'high');

        self::$claudeReply = json_encode([
            'name' => 'Lead capture',
            'nodes' => [
                ['key' => 'n1', 'node_type' => 'question', 'content_text' => 'Name?', 'input_type' => 'text', 'save_variable' => 'name'],
                ['key' => 'n2', 'node_type' => 'message', 'content_text' => 'Thanks {{name}}', 'is_start_node' => true],
                ['key' => 'n3', 'node_type' => 'teleport'],
                ['key' => 'n4', 'node_type' => 'time_delay', 'delay_seconds' => 999999],
            ],
            'edges' => [
                ['source_key' => 'n1', 'target_key' => 'n2', 'condition_value' => null],
                ['source_key' => 'n1', 'target_key' => 'n2', 'condition_value' => null],
                ['source_key' => 'n2', 'target_key' => 'n3'],
                ['source_key' => 'n2', 'target_key' => 'n4'],
            ],
        ]);
        $res = $this->postJson('/api/v1/ai/generate-flow', ['goal' => 'Capture leads'], $this->authHeaders())->assertOk();
        $res->assertJsonPath('data.name', 'Lead capture')->assertJsonCount(3, 'data.nodes')->assertJsonCount(2, 'data.edges');
        $nodes = collect($res->json('data.nodes'))->keyBy('key');
        $this->assertTrue($nodes['n2']['is_start_node']);
        $this->assertArrayNotHasKey('is_start_node', $nodes['n1']);
        $this->assertSame(10800, $nodes['n4']['delay_seconds']);
    }

    public function test_agent_knowledge_ask_and_suggest_reply(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->getJson('/api/v1/ai/agent/knowledge', $this->authHeaders())->assertOk()->assertJsonPath('data.knowledge', null);

        $contact = $this->makeContact();
        $msg = $this->makeInbound($contact, 'What are your hours?');

        // No knowledge yet → hasKnowledge false.
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $msg->conversation_id], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.hasKnowledge', false)->assertJsonPath('data.suggestion', '');

        $this->putJson('/api/v1/ai/agent/knowledge', ['content' => 'Open 9-5 Mon-Fri.', 'fileName' => 'about.md'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.knowledge.file_name', 'about.md');

        self::$claudeReply = 'We are open **9-5** on weekdays.';
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $msg->conversation_id], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.hasKnowledge', true)
            ->assertJsonPath('data.suggestion', 'We are open *9-5* on weekdays.');
        $call = collect(self::$sent)->last(fn ($s) => $s[0] === 'claude.complete');
        $this->assertStringContainsString('Open 9-5 Mon-Fri.', $call[1]);
        $this->assertSame([['role' => 'user', 'content' => 'What are your hours?']], $call[2]);
        // Draft only — nothing sent.
        $this->assertEmpty(array_filter(self::$sent, fn ($s) => str_starts_with($s[0], 'out.')));

        self::$claudeReply = 'Our hours are 9-5.';
        $this->postJson('/api/v1/ai/agent/ask', ['question' => 'Hours?', 'history' => [['role' => 'assistant', 'content' => 'Hello'], ['role' => 'user', 'content' => 'hey']]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.answer', 'Our hours are 9-5.')->assertJsonPath('data.hasKnowledge', true);

        // Manual trigger: greeting sent as 'ai' + AI mode on.
        self::$claudeReply = 'Hello! Ask me anything.';
        $this->postJson('/api/v1/ai/agent/trigger-conversation', ['conversation_id' => $msg->conversation_id], $this->authHeaders())->assertOk();
        $this->assertTrue((bool) Conversation::withoutGlobalScopes()->find($msg->conversation_id)->ai_agent_active);
        $this->assertContains(['out.sendText', $msg->conversation_id, 'Hello! Ask me anything.', 'ai'], self::$sent);

        $this->deleteJson('/api/v1/ai/agent/knowledge', [], $this->authHeaders())->assertOk()->assertJsonPath('data.removed', true);
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => '00000000-0000-4000-8000-000000000000'], $this->authHeaders())->assertNotFound();
    }
}
