<?php

namespace Tests\Feature\Growth\Bot;

use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationBotSession;
use App\Models\Deal;
use App\Models\Message;
use App\Models\Product;
use App\Models\Tag;
use App\Services\Bot\BotEngine;
use Tests\Feature\Growth\GrowthTestCase;

/** New builder steps, start triggers, drafts, the dry run and AI edits. */
class BotBuilderToolsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
    }

    private function flow(array $nodes, array $edges, array $fields = []): string
    {
        $id = $this->postJson('/api/v1/bot/flows', ['name' => uniqid('Flow '), 'trigger_keywords' => ['go']] + $fields, $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/bot/flows/{$id}/publish", ['nodes' => $this->nodes($nodes), 'edges' => $this->edges($edges)], $this->authHeaders())->assertOk();

        return $id;
    }

    /** ['a' => ['node_type' => …]] → the save payload; the first one is the start step. */
    private function nodes(array $nodes): array
    {
        $first = array_key_first($nodes);

        return array_map(fn ($id, $n) => ['client_id' => (string) $id, 'is_start_node' => $id === $first] + $n, array_keys($nodes), $nodes);
    }

    /** ['a' => 'b', 'b:found' => 'c'] → edges. */
    private function edges(array $edges): array
    {
        return array_map(function ($from, $to) {
            [$source, $branch] = explode(':', $from) + [1 => null];

            return ['source_node_id' => $source, 'target_node_id' => $to, 'condition_value' => $branch];
        }, array_keys($edges), $edges);
    }

    private function say(Contact $contact, string $text): bool
    {
        return app(BotEngine::class)->handleInbound($this->makeInbound($contact, $text));
    }

    /** @return string[] */
    private function texts(): array
    {
        return array_values(array_map(fn ($s) => $s[2], array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText')));
    }

    private function runOf(Contact $contact): ConversationBotSession
    {
        return $this->inTenant(fn () => ConversationBotSession::whereHas('conversation', fn ($q) => $q->where('contact_id', $contact->id))->firstOrFail());
    }

    public function test_tag_rules_look_at_contact_and_chat_tags(): void
    {
        $this->flow([
            'c' => ['node_type' => 'condition', 'conditions' => [['source' => 'tag', 'variable' => '', 'operator' => 'has', 'value' => 'VIP']]],
            'vip' => ['node_type' => 'end_session', 'content_text' => 'Welcome back!'],
            'all' => ['node_type' => 'end_session', 'content_text' => 'Hello.'],
        ], ['c:0' => 'vip', 'c:default' => 'all']);
        $plain = $this->makeContact('919800000001');
        $vip = $this->makeContact('919800000002');
        $this->inTenant(fn () => $vip->tags()->attach(Tag::create(['name' => 'vip'])->id));

        $this->assertTrue($this->say($plain, 'go'));
        $this->assertTrue($this->say($vip, 'go'));
        $this->assertSame(['Hello.', 'Welcome back!'], $this->texts());
        $this->assertSame('completed', $this->runOf($plain)->status);
    }

    public function test_wait_for_reply_continues_on_a_reply_or_when_time_is_up(): void
    {
        $this->flow([
            'ask' => ['node_type' => 'message', 'content_text' => 'Anything else?'],
            'w' => ['node_type' => 'wait_reply', 'wait_minutes' => 10, 'save_variable' => 'extra'],
            'yes' => ['node_type' => 'end_session', 'content_text' => 'Noted: @extra'],
            'no' => ['node_type' => 'end_session', 'content_text' => 'Closing for now.'],
        ], ['ask' => 'w', 'w:replied' => 'yes', 'w:timeout' => 'no']);
        $a = $this->makeContact('919800000001');
        $b = $this->makeContact('919800000002');
        $this->say($a, 'go');
        $this->say($b, 'go');
        $this->assertSame('waiting', $this->runOf($a)->status);

        $this->assertTrue($this->say($a, 'Gift wrap please'));
        $this->assertSame('Noted: Gift wrap please', last($this->texts()));

        // Too early, then due. The reply path can't run twice.
        $this->assertSame(0, app(BotEngine::class)->processDueDelays());
        $this->travel(11)->minutes();
        $this->assertSame(1, app(BotEngine::class)->processDueDelays());
        $this->assertSame('Closing for now.', last($this->texts()));
        $this->assertSame('completed', $this->runOf($b)->status);
        $this->assertFalse($this->say($b, 'hello?'));
    }

    public function test_search_product_sends_matches_or_takes_the_other_path(): void
    {
        $this->inTenant(function () {
            Product::create(['name' => 'Blue cotton shirt', 'price' => 1200, 'sale_price' => 999, 'currency' => 'INR', 'is_active' => true]);
            Product::create(['name' => 'Red shirt', 'price' => 800, 'currency' => 'INR', 'is_active' => true, 'stock' => 0]);
            Product::create(['name' => 'Hidden shirt', 'price' => 1, 'is_active' => false]);
        });
        $this->flow([
            'q' => ['node_type' => 'question', 'content_text' => 'What are you looking for?', 'input_type' => 'text'],
            's' => ['node_type' => 'search_product', 'search_source' => 'message', 'search_limit' => 5, 'content_text' => 'We have:', 'save_variable' => 'found'],
            'ok' => ['node_type' => 'end_session', 'content_text' => 'Seen: @found'],
            'none' => ['node_type' => 'end_session', 'content_text' => 'Nothing like that.'],
        ], ['q' => 's', 's:found' => 'ok', 's:not_found' => 'none']);

        $a = $this->makeContact('919800000001');
        $this->say($a, 'go');
        $this->say($a, 'a blue shirt');
        $this->assertSame(["We have:\n\n• Blue cotton shirt: 999.00 INR\n• Red shirt: 800.00 INR (out of stock)", 'Seen: Blue cotton shirt, Red shirt'], array_slice($this->texts(), 1));

        $b = $this->makeContact('919800000002');
        $this->say($b, 'go');
        $this->say($b, 'umbrella');
        $this->assertSame('Nothing like that.', last($this->texts()));
    }

    public function test_create_deal_adds_it_to_the_pipeline(): void
    {
        $this->flow([
            'q' => ['node_type' => 'question', 'content_text' => 'Budget?', 'input_type' => 'text', 'save_variable' => 'budget'],
            'd' => ['node_type' => 'create_deal', 'deal_title' => 'Lead {{name}}', 'deal_value' => '{{budget}}'],
            'ok' => ['node_type' => 'end_session', 'content_text' => 'Done'],
            'bad' => ['node_type' => 'end_session', 'content_text' => 'Error'],
        ], ['q' => 'd', 'd:created' => 'ok', 'd:error' => 'bad']);
        $c = $this->makeContact('919800000001', ['name' => 'Asha']);
        $this->say($c, 'go');
        $this->say($c, 'Rs 25,000');
        $this->assertSame('Done', last($this->texts()));
        $deal = $this->inTenant(fn () => Deal::with('stage')->sole());
        $this->assertSame(['Lead Asha', '25000.00', $c->id, 'open', null], [$deal->title, $deal->value, $deal->contact_id, $deal->status, $deal->created_by]);
        $this->assertSame('New inbound leads', $deal->stage->name);
    }

    public function test_first_message_and_any_message_triggers(): void
    {
        $end = fn (string $t) => ['e' => ['node_type' => 'end_session', 'content_text' => $t]];
        $this->flow($end('First'), [], ['trigger_type' => 'first_message']);
        $this->flow($end('Any'), [], ['trigger_type' => 'any_message']);
        $this->flow($end('Manual'), [], ['trigger_type' => 'manual', 'trigger_keywords' => ['secret']]);
        $c = $this->makeContact('919800000001');

        $this->assertTrue($this->say($c, 'Hello'));
        $this->assertFalse($this->say($c, 'secret')); // within a day of the last run, and keywords of a manual flow don't count
        $this->travel(25)->hours();
        $this->assertTrue($this->say($c, 'Hello again'));
        $this->assertSame(['First', 'Any'], $this->texts());

        // A chat somebody owns is left alone.
        $this->travel(25)->hours();
        $this->inTenant(fn () => Conversation::query()->update(['assignee_id' => $this->user->id]));
        $this->assertFalse($this->say($c, 'Still there?'));
    }

    public function test_abandoned_cart_flow_starts_with_a_template_and_knows_the_cart(): void
    {
        $template = $this->makeTemplate('cart_reminder');
        $id = $this->postJson('/api/v1/bot/flows', ['name' => 'Cart', 'trigger_type' => 'checkout_abandoned'], $this->authHeaders())->json('data.id');
        $problems = $this->postJson("/api/v1/bot/flows/{$id}/publish", ['nodes' => $this->nodes(['m' => ['node_type' => 'message', 'content_text' => 'Hi']]), 'edges' => []], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('data.code', 'CHATBOT_NOT_READY')->json('data.problems');
        $this->assertStringContainsString('template', $problems[0]);

        $engine = app(BotEngine::class);
        $contact = $this->makeContact('919800000001');
        $cart = ['customer_name' => 'Asha', 'recovery_url' => 'https://shop.example/r/1', 'order_total' => 'INR 900', 'currency' => 'INR'];
        $this->assertFalse($engine->startForAbandonedCheckout($contact, $cart), 'no live flow yet');

        $this->postJson("/api/v1/bot/flows/{$id}/publish", ['nodes' => $this->nodes([
            't' => ['node_type' => 'template', 'template_id' => $template->id, 'notify_template_variables' => ['1' => '{{recovery_url}}']],
            'w' => ['node_type' => 'wait_reply', 'wait_minutes' => 60],
        ]), 'edges' => $this->edges(['t' => 'w'])], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', true);
        $this->assertTrue($engine->startForAbandonedCheckout($contact, $cart));
        $sent = collect(self::$sent)->firstWhere(0, 'out.sendTemplate');
        $this->assertStringContainsString('https:\/\/shop.example\/r\/1', json_encode($sent));
        $this->assertFalse($engine->startForAbandonedCheckout($contact, $cart), 'already running in this chat');
    }

    public function test_drafts_stay_apart_until_published_and_live_customers_keep_their_place(): void
    {
        $id = $this->flow([
            'q' => ['node_type' => 'question', 'content_text' => 'Name?', 'input_type' => 'text', 'save_variable' => 'who'],
            'e' => ['node_type' => 'end_session', 'content_text' => 'Hi @who'],
        ], ['q' => 'e']);
        $contact = $this->makeContact();
        $this->say($contact, 'go');

        $live = $this->getJson("/api/v1/bot/flows/{$id}", $this->authHeaders())->assertJsonPath('data.draft', null)->json('data');
        $nodes = array_map(fn ($n) => ['client_id' => $n['id']] + array_diff_key(array_filter($n, fn ($v) => $v !== null), ['id' => 0]), $live['nodes']);
        usort($nodes, fn ($a, $b) => $b['node_type'] <=> $a['node_type']);
        $this->assertSame('end_session', $nodes[1]['node_type']);
        $nodes[1]['content_text'] = 'Welcome @who';
        $body = ['nodes' => $nodes, 'edges' => array_map(fn ($e) => array_intersect_key($e, array_flip(['source_node_id', 'target_node_id', 'condition_value'])), $live['edges'])];

        $this->putJson("/api/v1/bot/flows/{$id}/draft", $body, $this->authHeaders())->assertOk()
            ->assertJsonPath('data.draft.nodes.1.content_text', 'Welcome @who')->assertJsonPath('data.has_draft', true);
        $this->assertSame('Hi @who', $this->inTenant(fn () => BotNode::find($nodes[1]['client_id'])->content_text));
        $this->getJson('/api/v1/bot/flows', $this->authHeaders())->assertJsonPath('data.0.has_draft', true)->assertJsonMissingPath('data.0.draft');

        $this->deleteJson("/api/v1/bot/flows/{$id}/draft", [], $this->authHeaders())->assertOk()->assertJsonPath('data.draft', null);
        $this->putJson("/api/v1/bot/flows/{$id}/draft", $body, $this->authHeaders())->assertOk();
        $this->postJson("/api/v1/bot/flows/{$id}/publish", $body, $this->authHeaders())->assertOk()
            ->assertJsonPath('data.draft', null);
        $this->assertSame(2, $this->inTenant(fn () => BotNode::whereIn('id', array_column($nodes, 'client_id'))->where('flow_id', $id)->count()));

        // The customer was asked before the publish; the answer still lands, on the new text.
        $this->assertTrue($this->say($contact, 'Asha'));
        $this->assertSame('Welcome Asha', last($this->texts()));

        // Another flow can't take over this flow's step ids.
        $other = $this->postJson('/api/v1/bot/flows', ['name' => 'Other'], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$other}/save", $body, $this->authHeaders())->assertOk();
        $this->assertSame(2, $this->inTenant(fn () => BotNode::where('flow_id', $id)->count()));
        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->putJson("/api/v1/bot/flows/{$id}/draft", $body, $this->authHeaders())->assertNotFound();
        $this->postJson("/api/v1/bot/flows/{$id}/publish", $body, $this->authHeaders())->assertNotFound();
    }

    public function test_dry_run_walks_the_graph_and_changes_nothing(): void
    {
        $id = $this->postJson('/api/v1/bot/flows', ['name' => 'Dry'], $this->authHeaders())->json('data.id');
        $contact = $this->makeContact('919800000001', ['name' => 'Asha Rao']);
        $graph = [
            'nodes' => $this->nodes([
                'm' => ['node_type' => 'message', 'content_text' => 'Hi {{firstname}}', 'buttons' => ['Buy', 'Help']],
                'mail' => ['node_type' => 'question', 'content_text' => 'Email?', 'input_type' => 'email', 'save_variable' => 'mail'],
                'tag' => ['node_type' => 'set_tags', 'tags' => ['buyer']],
                'if' => ['node_type' => 'condition', 'conditions' => [['source' => 'tag', 'operator' => 'has', 'value' => 'buyer', 'variable' => '']]],
                'pay' => ['node_type' => 'collect_payment', 'payment_amount' => 100, 'content_text' => 'Pay here'],
                'hook' => ['node_type' => 'webhook', 'webhook_url' => 'https://api.example.com/x', 'webhook_expected_statuses' => ['200']],
                'deal' => ['node_type' => 'create_deal', 'deal_title' => 'Sale', 'deal_value' => '100'],
                'bye' => ['node_type' => 'end_session', 'content_text' => 'Thanks @mail'],
                'help' => ['node_type' => 'start-ai-agent'],
            ]),
            'edges' => $this->edges(['m:opt_1' => 'mail', 'm:opt_2' => 'help', 'mail' => 'tag', 'tag' => 'if', 'if:0' => 'pay', 'pay:paid' => 'hook', 'hook:200' => 'deal', 'deal:created' => 'bye']),
        ];
        $run = fn (array $more = []) => $this->postJson("/api/v1/bot/flows/{$id}/simulate", $graph + $more, $this->authHeaders())->assertOk()->json('data');

        $r = $run(['contact_id' => $contact->id, 'message' => 'hi']);
        $this->assertSame(['waiting', 'Hi Asha', 'reply'], [$r['status'], $r['steps'][0]['text'], $r['waiting']['kind']]);
        $r2 = $run(['contact_id' => $contact->id, 'message' => 'Neither', 'state' => $r['state']]);
        $this->assertSame(['waiting', 'm'], [$r2['status'], $r2['state']['node_id']]);
        $r = $run(['contact_id' => $contact->id, 'message' => 'buy', 'state' => $r['state']]);
        $r = $run(['message' => 'nope', 'state' => $r['state']]);
        $this->assertStringContainsString('valid email', $r['steps'][0]['text']);
        $r = $run(['message' => 'a@b.co', 'state' => $r['state']]);
        $this->assertSame(['tag', 'if', 'pay'], array_column($r['steps'], 'node_id'));
        $this->assertSame(['outcome', ['paid', 'expired', 'default']], [$r['waiting']['kind'], array_column($r['waiting']['options'], 'id')]);
        $r = $run(['outcome' => 'paid', 'state' => $r['state']]);
        $r = $run(['outcome' => '200', 'state' => $r['state']]);
        $this->assertSame(['completed', 'Thanks a@b.co'], [$r['status'], last($r['steps'])['text']]);
        $this->assertSame('a@b.co', $r['variables']['mail']);

        $this->assertSame([], self::$sent);
        $this->inTenant(function () use ($id) {
            $this->assertSame([0, 0, 0, 0, 0], [Message::count(), Deal::count(), Tag::count(), ConversationBotSession::count(), BotNode::where('flow_id', $id)->count()]);
            $this->assertNull(Contact::first()->attributes['mail'] ?? null);
        });

        $loop = ['nodes' => $this->nodes(['a' => ['node_type' => 'subscribe'], 'b' => ['node_type' => 'unsubscribe']]), 'edges' => $this->edges(['a' => 'b', 'b' => 'a'])];
        $this->postJson("/api/v1/bot/flows/{$id}/simulate", $loop, $this->authHeaders())->assertOk()->assertJsonPath('data.status', 'error');

        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $mine = $this->postJson('/api/v1/bot/flows', ['name' => 'Mine'], $this->authHeaders())->json('data.id');
        $this->postJson("/api/v1/bot/flows/{$mine}/simulate", $graph + ['contact_id' => $contact->id], $this->authHeaders())->assertStatus(422);
    }

    public function test_ai_edit_keeps_hidden_settings_and_refuses_invented_steps(): void
    {
        config(['services.anthropic.key' => 'test']);
        $tpl = '11111111-1111-4111-8111-111111111111';
        self::$claudeReply = json_encode(['name' => 'x', 'nodes' => [
            ['key' => 'a', 'node_type' => 'question', 'is_start_node' => true, 'content_text' => 'Your email?', 'input_type' => 'email', 'save_variable' => 'email'],
            ['key' => 't', 'node_type' => 'template', 'template_id' => 'changed-by-the-model'],
            ['key' => 'new', 'node_type' => 'end_session', 'content_text' => 'Bye'],
            ['key' => 'bad', 'node_type' => 'webhook', 'webhook_url' => 'https://evil.example'],
        ], 'edges' => [
            ['source_key' => 'a', 'target_key' => 't', 'condition_value' => null],
            ['source_key' => 't', 'target_key' => 'new', 'condition_value' => null],
            ['source_key' => 'new', 'target_key' => 'bad', 'condition_value' => null],
        ]]);
        $r = $this->postJson('/api/v1/ai/edit-flow', [
            'instruction' => 'Ask for the email first',
            'nodes' => [
                ['client_id' => 'a', 'node_type' => 'question', 'is_start_node' => true, 'content_text' => 'Name?', 'days_ahead' => 5],
                ['client_id' => 't', 'node_type' => 'template', 'template_id' => $tpl, 'label' => 'Offer'],
            ],
            'edges' => [['source_node_id' => 'a', 'target_node_id' => 't', 'condition_value' => null]],
        ], $this->authHeaders())->assertOk()->json('data');
        $nodes = array_column($r['nodes'], null, 'key');
        $this->assertSame(['a', 't', 'new'], array_keys($nodes));
        $this->assertSame(['Your email?', 5, true], [$nodes['a']['content_text'], $nodes['a']['days_ahead'], $nodes['a']['is_start_node']]);
        $this->assertSame([$tpl, 'Offer'], [$nodes['t']['template_id'], $nodes['t']['label']]);
        $this->assertCount(2, $r['edges']);
        $this->assertSame(0, $this->inTenant(fn () => BotFlow::count()));
    }
}
