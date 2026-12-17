<?php

namespace Tests\Feature\Growth;

use App\Models\Contact;

class InboxSmallItemsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
        config(['services.anthropic.key' => 'test-key']);
    }

    private function withKnowledge(): string
    {
        $this->putJson('/api/v1/ai/agent/knowledge', ['content' => 'Open 9-5 Mon-Fri.'], $this->authHeaders())->assertOk();

        return $this->makeInbound($this->makeContact(), 'What are your hours?')->conversation_id;
    }

    public function test_suggest_reply_returns_several_distinct_options(): void
    {
        $conversationId = $this->withKnowledge();
        self::$claudeReply = "We are open **9-5**.\n===\nOption 2: Hi! We are open 9 to 5, Monday to Friday. Anything else?\n===\nwe are open **9-5**.\n===\n\n===\nWould you like to visit this week?";

        $res = $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $conversationId], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.hasKnowledge', true)
            // The first option stays in `suggestion` for older clients.
            ->assertJsonPath('data.suggestion', 'We are open *9-5*.');
        $this->assertSame([
            'We are open *9-5*.',
            'Hi! We are open 9 to 5, Monday to Friday. Anything else?',
            'Would you like to visit this week?',
        ], $res->json('data.suggestions'));

        $call = collect(self::$sent)->last(fn ($s) => $s[0] === 'claude.complete');
        $this->assertStringContainsString('Write 3 different replies', $call[1]);
        $this->assertStringContainsString('Open 9-5 Mon-Fri.', $call[1]);
        // The customer's message is still the only turn; nothing is sent.
        $this->assertSame([['role' => 'user', 'content' => 'What are your hours?']], $call[2]);
        $this->assertEmpty(array_filter(self::$sent, fn ($s) => str_starts_with($s[0], 'out.')));
    }

    public function test_suggest_reply_with_a_single_answer_or_no_knowledge(): void
    {
        $contact = $this->makeContact('919800000002');
        $msg = $this->makeInbound($contact, 'Hi');
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $msg->conversation_id], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.hasKnowledge', false)->assertJsonPath('data.suggestions', []);

        $conversationId = $this->withKnowledge();
        self::$claudeReply = 'We are open 9-5.';
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $conversationId], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.suggestion', 'We are open 9-5.')
            ->assertJsonPath('data.suggestions', ['We are open 9-5.']);

        self::$claudeReply = '';
        $this->postJson('/api/v1/ai/agent/suggest-reply', ['conversation_id' => $conversationId], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.suggestion', '')->assertJsonPath('data.suggestions', []);
    }

    public function test_frequent_canned_responses_sort_by_usage(): void
    {
        $a = $this->postJson('/api/v1/canned-responses', ['title' => 'Hours', 'body' => 'We are open 9-5, {{name}}.'], $this->authHeaders())->assertCreated()->json('data.id');
        $b = $this->postJson('/api/v1/canned-responses', ['title' => 'Address', 'body' => 'MG Road, Pune.'], $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/canned-responses/{$b}/used", [], $this->authHeaders())->assertOk();
        $this->postJson("/api/v1/canned-responses/{$b}/used", [], $this->authHeaders())->assertOk();
        $this->postJson("/api/v1/canned-responses/{$a}/used", [], $this->authHeaders())->assertOk();

        $items = $this->getJson('/api/v1/canned-responses?per_page=100&sort=usage_count&order=desc', $this->authHeaders())->assertOk()->json('data');
        $items = $items['items'] ?? $items;
        $this->assertSame([$b, $a], array_column($items, 'id'));
        $this->assertSame([2, 1], array_column($items, 'usage_count'));
    }

    public function test_inbox_panel_edits_and_mutes_the_contact(): void
    {
        $msg = $this->makeInbound($this->makeContact('919800000003'), 'Hello');
        $contactId = $this->inTenant(fn () => Contact::query()->firstWhere('wa_id', '919800000003')->id);

        $this->patchJson("/api/v1/contacts/{$contactId}", ['name' => 'Asha Rao', 'email' => 'asha@example.com', 'lifecycle_stage' => 'customer'], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.name', 'Asha Rao')
            ->assertJsonPath('data.email', 'asha@example.com')
            ->assertJsonPath('data.lifecycle_stage', 'customer');
        $this->patchJson("/api/v1/contacts/{$contactId}", ['is_muted' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.is_muted', true);

        $this->getJson("/api/v1/conversations/{$msg->conversation_id}", $this->authHeaders())->assertOk()->assertJsonPath('data.contact.name', 'Asha Rao');
        $this->getJson("/api/v1/contacts/{$contactId}", $this->authHeaders())->assertOk()->assertJsonPath('data.is_muted', true);

        $this->patchJson("/api/v1/contacts/{$contactId}", ['is_muted' => false, 'email' => null], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.is_muted', false)->assertJsonPath('data.email', null);
        $this->patchJson("/api/v1/contacts/{$contactId}", ['email' => 'not-an-email'], $this->authHeaders())->assertStatus(422);
    }
}
