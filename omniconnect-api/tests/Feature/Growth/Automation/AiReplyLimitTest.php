<?php

namespace Tests\Feature\Growth\Automation;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\AI\AiAgentService;
use App\Services\Subscriptions\EntitlementService;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Tests\Feature\Growth\GrowthTestCase;

/** The plan's `ai_replies_per_month` stops the live AI agent. */
class AiReplyLimitTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        config(['services.anthropic.key' => 'test-key']);
        self::$claudeReply = 'We open at 9.';
        $this->seed(SubscriptionPlanSeeder::class);
        $plan = SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $plan->entitlements;
        $ent['limits']['ai_replies_per_month'] = 2;
        $plan->update(['entitlements' => $ent]);

        $this->createTenant();
        $this->inTenant(fn () => Subscription::create(['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay']));
        $this->putJson('/api/v1/ai/agent/knowledge', ['content' => 'Open 9-5.'], $this->authHeaders())->assertOk();
    }

    private function conversation(Message $m): Conversation
    {
        return Conversation::withoutGlobalScopes()->find($m->conversation_id);
    }

    private function aiReplies(): int
    {
        return count(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText' && $s[3] === 'ai'));
    }

    private function notices(): int
    {
        return count(array_filter(self::$sent, fn ($s) => $s[0] === 'notify' && $s[4] === 'AI reply limit reached'));
    }

    public function test_agent_hands_the_chat_back_at_the_limit_and_works_again_next_month(): void
    {
        $agent = app(AiAgentService::class);
        $contact = $this->makeContact();
        $msg = $this->makeInbound($contact, 'Hours?');
        $this->conversation($msg)->forceFill(['ai_agent_active' => true])->save();

        $this->assertTrue($agent->handleInbound($msg));
        $this->assertTrue($agent->handleInbound($this->makeInbound($contact, 'And Sunday?')));
        $this->assertSame(2, $this->aiReplies());

        // Limit reached: no reply, AI mode ends and the message goes on to the normal rules / team.
        $this->assertFalse($agent->handleInbound($this->makeInbound($contact, 'Hello?')));
        $this->assertSame(2, $this->aiReplies());
        $this->assertFalse((bool) $this->conversation($msg)->ai_agent_active);
        $this->assertSame(1, $this->notices());

        // A rule cannot start it either, and the owner is told only once.
        $this->assertFalse($this->inTenant(fn () => $agent->activateAndReply($this->conversation($msg))));
        $this->assertFalse((bool) $this->conversation($msg)->ai_agent_active);
        $this->assertSame(1, $this->notices());

        $this->postJson('/api/v1/ai/agent/trigger-conversation', ['conversation_id' => $msg->conversation_id], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('data.feature', 'ai_replies_per_month')->assertJsonPath('data.limit', 2);
        $this->assertSame(2, $this->aiReplies());

        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDay());
        $this->assertTrue($this->inTenant(fn () => $agent->activateAndReply($this->conversation($msg))));
        $this->assertSame(3, $this->aiReplies());
    }

    public function test_lapsed_account_gets_no_ai_replies(): void
    {
        Subscription::withoutGlobalScopes()->update(['status' => 'cancelled']);
        $msg = $this->makeInbound($this->makeContact(), 'Hours?');
        $this->conversation($msg)->forceFill(['ai_agent_active' => true])->save();

        $this->assertFalse(app(AiAgentService::class)->handleInbound($msg));
        $this->assertSame(0, $this->aiReplies());
        $this->postJson('/api/v1/ai/agent/trigger-conversation', ['conversation_id' => $msg->conversation_id], $this->authHeaders())
            ->assertStatus(402)->assertJsonPath('data.code', 'SUBSCRIPTION_REQUIRED');
    }
}
