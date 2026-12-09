<?php

namespace Tests\Feature\Growth\Bot;

use App\Models\BotEdge;
use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\Contact;
use App\Models\Message;
use App\Services\Bot\BotEngine;
use Database\Seeders\Growth\ChatbotTemplateSeeder;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * The chatbot builder's exact payloads (src/components/bot-builder/graph.ts + chatbots-view.tsx):
 * create as a draft, whole-graph save, template / AI / JSON imports, and the go-live guard.
 */
class BotBuilderContractTest extends GrowthTestCase
{
    /** What toGraph() sends for a flow using most node types (client ids are builder ids). */
    private function builderGraph(): array
    {
        return [
            'nodes' => [
                ['content_text' => 'Hi! What do you need?', 'buttons' => ['Track order', 'Talk to us'], 'media_items' => [], 'media_with_caption' => true,
                    'client_id' => 'message-a1b2c3d4', 'node_type' => 'message', 'position_x' => 340, 'position_y' => 160, 'is_start_node' => true],
                ['content_text' => 'Your order number?', 'input_type' => 'text', 'choice_source' => null, 'choices' => [], 'save_variable' => 'order_no',
                    'client_id' => 'question-11111111', 'node_type' => 'question', 'position_x' => 640, 'position_y' => 60, 'is_start_node' => false],
                ['conditions' => [['variable' => 'order_no', 'operator' => 'contains', 'value' => 'A-']],
                    'client_id' => 'condition-22222222', 'node_type' => 'condition', 'position_x' => 940, 'position_y' => 60, 'is_start_node' => false],
                ['spreadsheet_id' => '1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789', 'spreadsheet_name' => null, 'sheet_name' => 'Leads', 'data_action' => 'append',
                    'row_values' => [['name' => 'Phone', 'value' => '{{phone}}'], ['name' => 'Order', 'value' => '{{order_no}}']],
                    'label' => 'Log the lead', 'client_id' => 'google_sheet-33333333', 'node_type' => 'google_sheet', 'position_x' => 1240, 'position_y' => 0, 'is_start_node' => false],
                ['webhook_url' => 'https://api.example.com/orders', 'webhook_method' => 'POST', 'webhook_headers' => [['key' => 'X-Key', 'value' => 'abc']],
                    'webhook_query_params' => [], 'webhook_body_type' => 'raw', 'webhook_body_content_type' => 'application/json',
                    'webhook_body_template' => '{"order":"{{order_no}}"}', 'webhook_expected_statuses' => ['200', '404'],
                    'webhook_response_variables' => [['variableName' => 'order_status', 'responsePath' => 'data.status', 'targetType' => 'variable']],
                    'client_id' => 'webhook-44444444', 'node_type' => 'webhook', 'position_x' => 1240, 'position_y' => 190, 'is_start_node' => false],
                ['team_ids' => [], 'assignment_type' => 'round_robin', 'client_id' => 'assign_team-55555555', 'node_type' => 'assign_team', 'position_x' => 640, 'position_y' => 250, 'is_start_node' => false],
                ['chat_status' => 'pending', 'client_id' => 'update_chat_status-66666666', 'node_type' => 'update_chat_status', 'position_x' => 1540, 'position_y' => 0, 'is_start_node' => false],
                ['delay_seconds' => 120, 'client_id' => 'time_delay-77777777', 'node_type' => 'time_delay', 'position_x' => 1540, 'position_y' => 190, 'is_start_node' => false],
                ['content_text' => 'Pay here', 'payment_source' => 'create', 'payment_kind' => 'payment_link', 'payment_amount_mode' => 'fixed', 'payment_amount' => 499,
                    'payment_amount_variable' => null, 'payment_description' => null, 'payment_expiry_minutes' => 30,
                    'client_id' => 'collect_payment-88888888', 'node_type' => 'collect_payment', 'position_x' => 1840, 'position_y' => 190, 'is_start_node' => false],
                ['notify_country_code' => '91', 'notify_phone' => '9876543210', 'notify_message_type' => 'custom_text', 'content_text' => 'New lead {{phone}}',
                    'notify_template_id' => null, 'notify_template_variables' => [], 'notify_fallback_template_id' => null, 'notify_fallback_template_variables' => [],
                    'client_id' => 'notify_number-99999999', 'node_type' => 'notify_number', 'position_x' => 1840, 'position_y' => 0, 'is_start_node' => false],
                ['client_id' => 'start-ai-agent-aaaaaaaa', 'node_type' => 'start-ai-agent', 'position_x' => 2140, 'position_y' => 0, 'is_start_node' => false],
            ],
            'edges' => [
                ['source_node_id' => 'message-a1b2c3d4', 'target_node_id' => 'question-11111111', 'condition_value' => 'opt_1', 'sort_order' => 0],
                ['source_node_id' => 'message-a1b2c3d4', 'target_node_id' => 'assign_team-55555555', 'condition_value' => 'opt_2', 'sort_order' => 1],
                ['source_node_id' => 'question-11111111', 'target_node_id' => 'condition-22222222', 'condition_value' => null, 'sort_order' => 2],
                ['source_node_id' => 'condition-22222222', 'target_node_id' => 'google_sheet-33333333', 'condition_value' => '0', 'sort_order' => 3],
                ['source_node_id' => 'condition-22222222', 'target_node_id' => 'webhook-44444444', 'condition_value' => 'default', 'sort_order' => 4],
                ['source_node_id' => 'google_sheet-33333333', 'target_node_id' => 'update_chat_status-66666666', 'condition_value' => null, 'sort_order' => 5],
                ['source_node_id' => 'webhook-44444444', 'target_node_id' => 'time_delay-77777777', 'condition_value' => '200', 'sort_order' => 6],
                ['source_node_id' => 'time_delay-77777777', 'target_node_id' => 'collect_payment-88888888', 'condition_value' => null, 'sort_order' => 7],
                ['source_node_id' => 'update_chat_status-66666666', 'target_node_id' => 'notify_number-99999999', 'condition_value' => null, 'sort_order' => 8],
                ['source_node_id' => 'notify_number-99999999', 'target_node_id' => 'start-ai-agent-aaaaaaaa', 'condition_value' => null, 'sort_order' => 9],
            ],
        ];
    }

    public function test_create_is_a_draft_and_keeps_the_full_name_and_keywords(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->postJson('/api/v1/bot/flows', [
            'name' => 'Order tracking bot', 'trigger_keywords' => ['track', 'order status'], 'trigger_match' => 'exact', 'is_active' => false,
        ], $this->authHeaders())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Order tracking bot')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.trigger_keywords', ['track', 'order status'])
            ->assertJsonPath('data.trigger_match', 'exact');

        // No keywords: the builder sends null.
        $this->postJson('/api/v1/bot/flows', ['name' => 'Manual bot', 'trigger_keywords' => null, 'trigger_match' => 'exact', 'is_active' => false], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.trigger_keywords', null);

        // API callers that omit is_active (or ask for true) still get a Draft: an empty bot never goes live.
        $this->postJson('/api/v1/bot/flows', ['name' => 'API bot'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/bot/flows', ['name' => 'Eager bot', 'is_active' => true], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.is_active', false);

        // The list card reads is_active, trigger_keywords, nodes and the run funnel.
        $this->getJson('/api/v1/bot/flows?per_page=24', $this->authHeaders())->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'is_active', 'trigger_keywords', 'nodes', 'edges', 'triggered', 'steps_finished', 'finished', 'updated_at']]]);
    }

    public function test_save_whole_graph_with_every_branch_kind_and_go_live_guard(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Support', 'trigger_keywords' => null, 'trigger_match' => 'exact', 'is_active' => false], $this->authHeaders())
            ->json('data.id');

        // Empty flow can't go live.
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('data.code', 'CHATBOT_NOT_READY')
            ->assertJsonPath('data.problems.0', 'Add at least one step and connect it to Start.');

        $res = $this->putJson("/api/v1/bot/flows/{$flowId}/save", $this->builderGraph(), $this->authHeaders())
            ->assertOk()->assertJsonCount(11, 'data.nodes')->assertJsonCount(10, 'data.edges');
        $nodes = collect($res->json('data.nodes'));
        $sheet = $nodes->firstWhere('node_type', 'google_sheet');
        $this->assertSame('1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789', $sheet['spreadsheet_id']);
        $this->assertSame('Leads', $sheet['sheet_name']);
        $this->assertSame('Log the lead', $sheet['label']);
        $this->assertSame([['name' => 'Phone', 'value' => '{{phone}}'], ['name' => 'Order', 'value' => '{{order_no}}']], $sheet['row_values']);
        $this->assertSame(['200', '404'], $nodes->firstWhere('node_type', 'webhook')['webhook_expected_statuses']);
        $this->assertTrue($nodes->firstWhere('node_type', 'message')['is_start_node']);
        $this->assertSame(1, $nodes->where('is_start_node', true)->count());
        $this->assertEqualsCanonicalizing(['opt_1', 'opt_2', null, '0', 'default', null, '200', null, null, null], collect($res->json('data.edges'))->pluck('condition_value')->all());
        // Edge ids point at the saved node ids (the builder reloads its canvas from this).
        $edge = collect($res->json('data.edges'))->firstWhere('condition_value', '0');
        $this->assertSame($nodes->firstWhere('node_type', 'condition')['id'], $edge['source_node_id']);
        $this->assertSame($sheet['id'], $edge['target_node_id']);

        // The team step has no team → the guard lists it.
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('data.problems', ['The "Assign team" step needs a team.']);
        $this->assertFalse($this->inTenant(fn () => BotFlow::find($flowId)->is_active));

        $graph = $this->builderGraph();
        $graph['nodes'][5]['team_ids'] = [$this->inTenant(fn () => \App\Models\Team::create(['name' => 'Support'])->id)];
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", $graph, $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', true);
        // Turning off and renaming are never blocked.
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => false], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['name' => 'Support desk'], $this->authHeaders())->assertOk()->assertJsonPath('data.name', 'Support desk');
        // Settings dialog payload.
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['trigger_keywords' => ['help'], 'trigger_match' => 'contains', 'description' => null], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.trigger_keywords', ['help'])->assertJsonPath('data.trigger_match', 'contains');
    }

    public function test_a_step_missing_required_config_blocks_going_live(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Sheet bot', 'is_active' => false], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", ['nodes' => [
            ['spreadsheet_id' => null, 'spreadsheet_name' => null, 'sheet_name' => 'Sheet1', 'data_action' => 'append', 'row_values' => [['name' => 'Phone', 'value' => '{{phone}}']],
                'client_id' => 'g', 'node_type' => 'google_sheet', 'position_x' => 0, 'position_y' => 0, 'is_start_node' => true],
        ], 'edges' => []], $this->authHeaders())->assertOk();

        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('data.problems', ['The "Google sheet" step needs a spreadsheet, sheet and columns.']);

        // No step marked as start.
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", ['nodes' => [
            ['content_text' => 'Hi', 'buttons' => [], 'media_items' => [], 'client_id' => 'm', 'node_type' => 'message', 'position_x' => 0, 'position_y' => 0, 'is_start_node' => false],
        ], 'edges' => []], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('data.problems', ['Connect a step to Start.']);
    }

    public function test_every_template_imports_as_a_draft_the_builder_can_open_and_save(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->seed(ChatbotTemplateSeeder::class);
        $templates = $this->getJson('/api/v1/chatbot-templates', $this->authHeaders())->assertOk()->json('data');
        $this->assertNotEmpty($templates);

        foreach ($templates as $t) {
            // chatbots-view.tsx templateGraph(): client_id = the template node id.
            $nodes = array_map(function ($n) {
                $id = $n['id'];
                unset($n['id']);

                return $n + ['client_id' => $id, 'position_x' => (float) ($n['position_x'] ?? 0), 'position_y' => (float) ($n['position_y'] ?? 0), 'is_start_node' => ! empty($n['is_start_node'])];
            }, $t['flow']['nodes']);
            $edges = array_map(fn ($e, $i) => ['source_node_id' => $e['source_node_id'], 'target_node_id' => $e['target_node_id'], 'condition_value' => $e['condition_value'] ?? null, 'sort_order' => $i],
                $t['flow']['edges'], array_keys($t['flow']['edges']));

            $flow = $this->postJson('/api/v1/bot/flows/import', [
                'name' => $t['name'].' copy', 'trigger_keywords' => null, 'trigger_match' => 'exact', 'is_active' => false, 'description' => $t['description'],
                'nodes' => $nodes, 'edges' => $edges,
            ], $this->authHeaders())->assertCreated()->assertJsonPath('data.is_active', false)->json('data');

            $this->assertCount(count($nodes), $flow['nodes'], $t['slug']);
            $this->assertCount(count($edges), $flow['edges'], $t['slug']);
            $this->assertSame(1, collect($flow['nodes'])->where('is_start_node', true)->count(), $t['slug']);

            // Re-saving what the builder loaded (ids as client ids) round-trips.
            $resave = [
                'nodes' => array_map(fn ($n) => array_diff_key($n, ['id' => 1, 'media' => 1]) + ['client_id' => $n['id']], $flow['nodes']),
                'edges' => array_map(fn ($e) => array_intersect_key($e, array_flip(['source_node_id', 'target_node_id', 'condition_value', 'sort_order'])), $flow['edges']),
            ];
            $this->putJson("/api/v1/bot/flows/{$flow['id']}/save", $resave, $this->authHeaders())->assertOk()->assertJsonCount(count($nodes), 'data.nodes');
        }
    }

    public function test_ai_generated_flow_imports_with_layout(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        // generatedGraph(): key → client_id, positions laid out by depth, edges source_key → source_node_id.
        $this->postJson('/api/v1/bot/flows/import', [
            'name' => 'Department router', 'description' => 'Routes the customer', 'is_active' => false,
            'nodes' => [
                ['content_text' => 'What can we help with?', 'input_type' => 'choice', 'choices' => ['Sales', 'Support'], 'save_variable' => 'department',
                    'client_id' => 'n1', 'node_type' => 'question', 'position_x' => 340, 'position_y' => 80, 'is_start_node' => true],
                ['conditions' => [['variable' => 'department', 'operator' => 'equals', 'value' => 'Sales']], 'client_id' => 'n2', 'node_type' => 'condition', 'position_x' => 660, 'position_y' => 80, 'is_start_node' => false],
                ['content_text' => 'Sales here.', 'client_id' => 'n3', 'node_type' => 'message', 'position_x' => 980, 'position_y' => 80, 'is_start_node' => false],
                ['tags' => ['support'], 'client_id' => 'n4', 'node_type' => 'set_tags', 'position_x' => 980, 'position_y' => 300, 'is_start_node' => false],
            ],
            'edges' => [
                ['source_node_id' => 'n1', 'target_node_id' => 'n2', 'condition_value' => null, 'sort_order' => 0],
                ['source_node_id' => 'n2', 'target_node_id' => 'n3', 'condition_value' => '0', 'sort_order' => 1],
                ['source_node_id' => 'n2', 'target_node_id' => 'n4', 'condition_value' => 'default', 'sort_order' => 2],
            ],
        ], $this->authHeaders())->assertCreated()->assertJsonPath('data.is_active', false)->assertJsonCount(4, 'data.nodes')->assertJsonCount(3, 'data.edges');
    }

    public function test_button_and_choice_options_follow_their_own_branch(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Menu', 'trigger_keywords' => ['menu'], 'trigger_match' => 'exact', 'is_active' => false], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            'nodes' => [
                ['client_id' => 'm', 'node_type' => 'message', 'is_start_node' => true, 'content_text' => 'Pick one', 'buttons' => ['Sales', 'Support', 'Other'], 'position_x' => 0, 'position_y' => 0],
                ['client_id' => 'sales', 'node_type' => 'message', 'content_text' => 'Sales path', 'position_x' => 300, 'position_y' => 0, 'is_start_node' => false],
                ['client_id' => 'q', 'node_type' => 'question', 'content_text' => 'Which product?', 'input_type' => 'choice', 'choice_source' => 'manual', 'choices' => ['Phone', 'Laptop'], 'position_x' => 300, 'position_y' => 200, 'is_start_node' => false],
                ['client_id' => 'fallback', 'node_type' => 'message', 'content_text' => 'Any other path', 'position_x' => 300, 'position_y' => 400, 'is_start_node' => false],
                ['client_id' => 'laptop', 'node_type' => 'message', 'content_text' => 'Laptop path', 'position_x' => 600, 'position_y' => 200, 'is_start_node' => false],
                ['client_id' => 'phone', 'node_type' => 'message', 'content_text' => 'Phone path', 'position_x' => 600, 'position_y' => 0, 'is_start_node' => false],
            ],
            'edges' => [
                ['source_node_id' => 'm', 'target_node_id' => 'sales', 'condition_value' => 'opt_1'],
                ['source_node_id' => 'm', 'target_node_id' => 'q', 'condition_value' => 'opt_2'],
                ['source_node_id' => 'm', 'target_node_id' => 'fallback', 'condition_value' => 'default'],
                ['source_node_id' => 'q', 'target_node_id' => 'phone', 'condition_value' => 'opt_1'],
                ['source_node_id' => 'q', 'target_node_id' => 'laptop', 'condition_value' => 'opt_2'],
            ],
        ], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())->assertOk();

        $engine = app(BotEngine::class);
        $texts = fn () => array_values(array_map(fn ($s) => $s[2], array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText')));
        $interactiveBodies = fn () => array_values(array_map(fn ($s) => $s[2]['body']['text'] ?? null, array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendInteractive')));

        // Support (opt_2) → the choice question; "Laptop" (opt_2) → the laptop path.
        $a = $this->makeContact('919800000011', ['name' => 'A']);
        $this->assertTrue($engine->handleInbound($this->makeInbound($a, 'menu')));
        self::$sent = [];
        $this->assertTrue($engine->handleInbound($this->reply($a, 'opt_2', 'Support')));
        $this->assertSame(['Which product?'], $interactiveBodies());
        self::$sent = [];
        $this->assertTrue($engine->handleInbound($this->reply($a, 'opt_2', 'Laptop')));
        $this->assertSame(['Laptop path'], $texts());

        // Sales (opt_1) → its own branch.
        $b = $this->makeContact('919800000012', ['name' => 'B']);
        $engine->handleInbound($this->makeInbound($b, 'menu'));
        self::$sent = [];
        $engine->handleInbound($this->reply($b, 'opt_1', 'Sales'));
        $this->assertSame(['Sales path'], $texts());

        // Other (opt_3) has no edge of its own → the default edge.
        $c = $this->makeContact('919800000013', ['name' => 'C']);
        $engine->handleInbound($this->makeInbound($c, 'menu'));
        self::$sent = [];
        $engine->handleInbound($this->reply($c, 'opt_3', 'Other'));
        $this->assertSame(['Any other path'], $texts());
        $this->assertSame(3, $this->inTenant(fn () => BotEdge::where('flow_id', $flowId)->where('source_node_id', BotNode::where('flow_id', $flowId)->where('is_start_node', true)->value('id'))->count()));
    }

    private function reply(Contact $contact, string $id, string $title): Message
    {
        $inbound = $this->makeInbound($contact, $title);

        return $this->inTenant(function () use ($inbound, $id, $title) {
            $inbound->forceFill(['type' => 'interactive', 'payload' => ['interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]]])->save();

            return $inbound->fresh();
        });
    }
}
