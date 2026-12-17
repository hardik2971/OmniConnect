<?php

namespace Tests\Feature\Growth;

use App\Models\BotFlow;
use App\Models\BotFlowRun;
use App\Models\BotNode;
use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\VoiceBot;
use App\Services\Inbox\CannedAutoReplyService;
use Illuminate\Support\Facades\DB;

/** List filters and columns: chatbot trigger filter and run stats, where AI agents are used, staff and quick reply filters, quick reply variables. */
class ListsSmallItemsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
    }

    public function test_chatbots_filter_by_trigger_and_carry_run_stats_without_a_query_per_flow(): void
    {
        $keyword = $this->postJson('/api/v1/bot/flows', ['name' => 'Keyword bot', 'is_active' => false], $this->authHeaders())->assertCreated()->json('data.id');
        $cart = $this->postJson('/api/v1/bot/flows', ['name' => 'Cart bot', 'trigger_type' => 'checkout_abandoned', 'is_active' => false], $this->authHeaders())->assertCreated()->json('data.id');
        $conversation = $this->makeInbound($this->makeContact(), 'hi')->conversation;
        $this->inTenant(function () use ($keyword, $conversation) {
            foreach (['completed', 'completed', 'handed_off'] as $status) {
                BotFlowRun::create(['flow_id' => $keyword, 'conversation_id' => $conversation->id, 'status' => $status, 'step_count' => 2, 'started_at' => now()]);
            }
        });

        $this->getJson('/api/v1/bot/flows?trigger_type=checkout_abandoned', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $cart)->assertJsonPath('data.0.triggered', 0);
        $this->getJson('/api/v1/bot/flows?trigger_type=nope', $this->authHeaders())->assertUnprocessable();

        // Run counts for the whole page come from one grouped query, not one per flow.
        DB::enableQueryLog();
        $this->getJson('/api/v1/bot/flows?trigger_type=keyword', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $keyword)
            ->assertJsonPath('data.0.triggered', 3)->assertJsonPath('data.0.finished', 2);
        $runQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'bot_flow_runs'))->count();
        $this->assertSame(1, $runQueries);
    }

    public function test_ai_agents_list_shows_where_each_one_is_used(): void
    {
        $sales = $this->postJson('/api/v1/ai/chatbots', ['name' => 'Sales'], $this->authHeaders())->assertCreated()->json('data.id');
        $support = $this->postJson('/api/v1/ai/chatbots', ['name' => 'Support', 'is_default' => true], $this->authHeaders())->assertCreated()->json('data.id');
        foreach (['To sales 1', 'To sales 2'] as $name) {
            $this->postJson('/api/v1/rules', ['name' => $name, 'trigger_type' => 'new-message', 'action_type' => 'start-ai-agent', 'action_config' => ['ai_chatbot_id' => $sales], 'is_active' => true], $this->authHeaders())->assertCreated();
        }
        $this->inTenant(function () use ($sales) {
            $flow = BotFlow::create(['name' => 'Flow', 'trigger_type' => 'keyword', 'is_active' => false]);
            BotNode::create(['flow_id' => $flow->id, 'node_type' => 'ai_agent', 'ai_chatbot_id' => $sales]);
            BotNode::create(['flow_id' => $flow->id, 'node_type' => 'ai_agent', 'ai_chatbot_id' => $sales]); // same flow counts once
            VoiceBot::create(['name' => 'Phone', 'voice' => 'alloy', 'language' => 'en', 'greeting' => 'Hello', 'instructions' => 'Help', 'ai_chatbot_id' => $sales]);
        });

        $rows = collect($this->getJson('/api/v1/ai/chatbots', $this->authHeaders())->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['rules' => 2, 'flows' => 1, 'voice_bots' => 1], $rows[$sales]['used_in']);
        $this->assertSame(['rules' => 0, 'flows' => 0, 'voice_bots' => 0], $rows[$support]['used_in']);
    }

    public function test_staff_list_searches_and_filters_by_status(): void
    {
        $this->postJson('/api/v1/staff', ['name' => 'Asha Rao', 'designation' => 'Dentist', 'is_active' => true], $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/staff', ['name' => 'Ravi Kumar', 'designation' => 'Hygienist', 'is_active' => false], $this->authHeaders())->assertCreated();

        $this->getJson('/api/v1/staff?search=hygien', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Ravi Kumar');
        $this->getJson('/api/v1/staff?status=active', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Asha Rao');
        $this->getJson('/api/v1/staff?status=inactive', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Ravi Kumar');
    }

    public function test_quick_replies_filter_by_status(): void
    {
        $this->postJson('/api/v1/canned-responses', ['title' => 'On', 'body' => 'a'], $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/canned-responses', ['title' => 'Off', 'body' => 'b', 'is_active' => false], $this->authHeaders())->assertCreated();

        $this->getJson('/api/v1/canned-responses?is_active=0', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.title', 'Off');
        $this->getJson('/api/v1/canned-responses?is_active=1', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.title', 'On');
    }

    public function test_quick_reply_variables_are_filled(): void
    {
        $contact = new Contact(['name' => 'Asha Rao', 'wa_id' => '919800000001', 'email' => 'asha@example.com']);
        $this->assertSame(
            'Hi Asha (Asha Rao, +919800000001, asha@example.com) from Test Biz. {{order_id}}',
            CannedResponse::render('Hi {{first_name}} ({{ name }}, {{phone}}, {{email}}) from {{business_name}}. {{order_id}}', $contact, 'Test Biz'),
        );
        $this->assertSame('Hi , ', CannedResponse::render('Hi {{first_name}}, {{email}}', null, null));

        // The automatic reply fills them too.
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save();
        $this->postJson('/api/v1/canned-responses', [
            'title' => 'Hours', 'body' => 'Hi {{first_name}}, {{business_name}} opens at 9.', 'auto_reply' => true, 'trigger_keywords' => ['hours'],
        ], $this->authHeaders())->assertCreated();
        $message = $this->makeInbound($this->makeContact('919800000002', ['name' => 'Ravi Kumar']), 'your hours?');
        $this->assertTrue(app(CannedAutoReplyService::class)->handle($message));
        $this->assertSame('Hi Ravi, Test Biz opens at 9.', $this->inTenant(fn () => $message->conversation->messages()->where('direction', 'outbound')->value('text')));
    }
}
