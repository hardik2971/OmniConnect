<?php

namespace Tests\Feature\Growth\Bot;

use App\Models\BotNode;
use App\Models\Contact;
use App\Models\ConversationBotSession;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseEntry;
use App\Models\Message;
use App\Services\AI\AiAgentService;
use App\Services\Bot\BotEngine;
use App\Services\Rules\RuleEngine;
use App\Services\WhatsApp\WebhookProcessor;
use Tests\Feature\Growth\GrowthTestCase;

/** Replies exactly as Meta's webhook delivers them, through the real payload mapping. */
class InboundRepliesTest extends GrowthTestCase
{
    private function fromMeta(Contact $contact, array $interactive): Message
    {
        $map = new \ReflectionMethod(WebhookProcessor::class, 'mapInbound');
        [$fields, $payload] = $map->invoke(app(WebhookProcessor::class), $this->business, 'interactive', ['type' => 'interactive', 'interactive' => $interactive]);
        $message = $this->makeInbound($contact, (string) $fields['text']);

        return $this->inTenant(function () use ($message, $payload) {
            $message->forceFill(['type' => 'interactive', 'payload' => $payload])->save();

            return $message->fresh();
        });
    }

    private function flow(array $nodes, string $keyword = 'hi'): string
    {
        $id = $this->postJson('/api/v1/bot/flows', ['name' => 'Flow '.$keyword, 'trigger_keywords' => [$keyword]], $this->authHeaders())->json('data.id');
        $edges = [];
        foreach (array_keys($nodes) as $i) {
            $nodes[$i] += ['client_id' => "n{$i}", 'is_start_node' => $i === 0];
            if ($i) {
                $edges[] = ['source_node_id' => 'n'.($i - 1), 'target_node_id' => "n{$i}"];
            }
        }
        $this->putJson("/api/v1/bot/flows/{$id}/save", compact('nodes', 'edges'), $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$id}", ['is_active' => true], $this->authHeaders())->assertOk();

        return $id;
    }

    private function texts(): array
    {
        return array_column(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'), 2);
    }

    public function test_a_tap_on_a_button_with_a_shortened_title_advances_the_chatbot(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->flow([
            ['node_type' => 'message', 'content_text' => 'What do you need?', 'buttons' => ['Talk to the sales team today', 'Support'], 'save_variable' => 'topic'],
            ['node_type' => 'message', 'content_text' => 'You chose @topic.'],
        ]);
        $contact = $this->makeContact();
        $engine = app(BotEngine::class);
        $this->assertTrue($engine->handleInbound($this->makeInbound($contact, 'hi')));

        // WhatsApp sends back the title cut to 20 characters, so only the id identifies the button.
        $this->assertTrue($engine->handleInbound($this->fromMeta($contact, ['type' => 'button_reply', 'button_reply' => ['id' => 'opt_1', 'title' => 'Talk to the sales te']])));
        $this->assertContains('You chose Talk to the sales team today.', $this->texts());
    }

    public function test_form_answers_resume_the_chatbot_and_show_in_the_inbox(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->flow([
            ['node_type' => 'message', 'content_text' => 'Fill this in'],
            ['node_type' => 'message', 'content_text' => 'Thanks @full_name.'],
        ]);
        $contact = $this->makeContact();
        $conversation = $this->makeInbound($contact, 'hello')->conversation_id;
        $this->inTenant(function () use ($flowId, $conversation) {
            $node = BotNode::where('flow_id', $flowId)->where('is_start_node', true)->first();
            $node->forceFill(['node_type' => 'whatsapp_flow'])->save();
            ConversationBotSession::create(['conversation_id' => $conversation, 'flow_id' => $flowId, 'current_node_id' => $node->id, 'status' => 'active', 'variables' => [], 'started_at' => now()]);
        });

        $message = $this->fromMeta($contact, ['type' => 'nfm_reply', 'nfm_reply' => ['name' => 'flow', 'body' => 'Sent', 'response_json' => '{"full_name":"Asha Rao","flow_token":"t"}']]);
        $this->assertTrue(app(BotEngine::class)->handleInbound($message));
        $this->assertContains('Thanks Asha Rao.', $this->texts());

        $shown = collect($this->getJson("/api/v1/conversations/{$conversation}/messages", $this->authHeaders())->assertOk()->json('data'))->firstWhere('id', $message->id);
        $this->assertSame('Asha Rao', $shown['interactive']['flow_response']['full_name']);
    }

    public function test_every_run_is_counted_and_listed(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $first = $this->flow([['node_type' => 'message', 'content_text' => 'One']], 'one');
        $second = $this->flow([['node_type' => 'message', 'content_text' => 'Pick', 'buttons' => ['A', 'B']]], 'two');
        $contact = $this->makeContact('919800000001', ['name' => 'Asha']);
        $engine = app(BotEngine::class);
        foreach (['one', 'one', 'two', 'one'] as $text) {
            $this->assertTrue($engine->handleInbound($this->makeInbound($contact, $text)));
        }

        $flows = collect($this->getJson('/api/v1/bot/flows', $this->authHeaders())->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([3, 3], [$flows[$first]['triggered'], $flows[$first]['finished']]);
        $this->assertSame([1, 0], [$flows[$second]['triggered'], $flows[$second]['finished']]);

        $this->getJson("/api/v1/bot/flows/{$first}/runs", $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('data.0.contact_name', 'Asha')->assertJsonPath('data.0.status', 'completed');
        $this->getJson("/api/v1/bot/flows/{$second}/runs?status=replaced", $this->authHeaders())->assertJsonPath('pagination.total', 1);
        $this->getJson("/api/v1/bot/flows/{$second}/runs?status=nonsense", $this->authHeaders())->assertStatus(422);

        $this->getJson('/api/v1/bot/flows?is_active=false', $this->authHeaders())->assertJsonPath('pagination.total', 0);
        $this->postJson("/api/v1/bot/flows/{$first}/duplicate", [], $this->authHeaders())->assertCreated()->assertJsonPath('data.is_active', false);

        // Another workspace sees none of it.
        $other = $first;
        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/bot/flows/{$other}/runs", $this->authHeaders())->assertNotFound();
    }

    public function test_keyword_rule_messages_use_the_contact_name(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->postJson('/api/v1/rules', [
            'name' => 'Price', 'trigger_type' => 'new-message', 'action_type' => 'send-message', 'is_active' => true,
            'filter_conditions' => ['groups' => [['id' => 'g1', 'conditions' => [
                ['id' => 'c1', 'type' => 'incoming-message', 'value' => ['keywords' => ['price'], 'matchingMethod' => 'contains']],
            ]]], 'totalConditions' => 1],
            'action_config' => ['messageType' => 'text', 'text' => 'Hi {{name}}, plans start at 499. {{unknown}}'],
        ], $this->authHeaders())->assertCreated();
        app(RuleEngine::class)->runRulesForInbound($this->makeInbound($this->makeContact('919800000001', ['name' => 'Asha']), 'price please'));
        $this->assertContains('Hi Asha, plans start at 499. {{unknown}}', $this->texts());
    }

    public function test_large_knowledge_is_chosen_by_the_question(): void
    {
        $this->createTenant();
        $this->inTenant(function () {
            $kb = KnowledgeBase::create(['name' => 'FAQ']);
            KnowledgeBaseEntry::create(['knowledge_base_id' => $kb->id, 'title' => 'Warranty for ceramic tiles', 'content' => 'Ten years.', 'is_active' => true])->forceFill(['updated_at' => now()->subYear()])->saveQuietly();
            foreach (range(1, 30) as $i) {
                KnowledgeBaseEntry::create(['knowledge_base_id' => $kb->id, 'title' => "Topic {$i}", 'content' => str_repeat("filler {$i} ", 200), 'is_active' => true]);
            }
            $agent = app(AiAgentService::class);
            $this->assertStringNotContainsString('Ten years.', $agent->knowledgeContext());
            $this->assertStringContainsString('Ten years.', $agent->knowledgeContext('How long is the warranty on tiles?'));
            $this->assertLessThanOrEqual(AiAgentService::MAX_KB_CHARS + 100, mb_strlen($agent->knowledgeContext('warranty')));
        });
    }
}
