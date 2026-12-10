<?php

namespace App\Services\Sequences {
    if (! class_exists(SequenceEngine::class)) {
        class SequenceEngine
        {
            public function startRecipient(string $businessId, string $conversationId, string $contactId, string $sequenceId, ?string $sourceRef = null): void {}
        }
    }
}

namespace Tests\Feature\Growth\Automation {

    use App\Events\Domain\InboundMessageReceived;
    use App\Listeners\Automation\HandleInboundAutomation;
    use App\Models\AutomationRule;
    use App\Models\Conversation;
    use App\Models\CustomerUnresponsiveJob;
    use App\Models\Message;
    use App\Services\Bot\BotEngine;
    use App\Services\Rules\AutomationUsageService;
    use App\Services\Rules\CustomerUnresponsiveService;
    use App\Services\Sequences\SequenceEngine;
    use App\Services\Subscriptions\EntitlementService;
    use Database\Seeders\Growth\BuiltInRuleSeeder;
    use Tests\Feature\Growth\GrowthTestCase;

    class RuleEngineTest extends GrowthTestCase
    {
        public static ?int $limit = null;

        public static array $bot = [];

        protected function setUp(): void
        {
            parent::setUp();
            self::$limit = null;
            self::$bot = [];

            // Recording stand-ins for the other sub-agents' engines (plain objects: the
            // engine resolves them from the container without type constraints).
            $this->app->instance(BotEngine::class, new class
            {
                public function handleInbound($m): bool
                {
                    RuleEngineTest::$bot[] = ['handleInbound', $m->id];

                    return false;
                }

                public function startSession($c, string $flowId, $trigger = null): bool
                {
                    RuleEngineTest::$bot[] = ['startSession', $flowId];

                    return true;
                }

                public function endActiveSession($c, string $reason = 'ended'): void
                {
                    RuleEngineTest::$bot[] = ['endActiveSession', $reason];
                }

                public function hasActiveSession($c): bool
                {
                    return false;
                }
            });
            $this->app->instance(EntitlementService::class, new class
            {
                public function limitFor(string $businessId, string $key): ?int
                {
                    return RuleEngineTest::$limit;
                }

                public function checkLimit(string $businessId, string $limitKey, int $adding = 1): array
                {
                    return ['allowed' => true, 'reason' => null];
                }
            });
            $this->app->instance(SequenceEngine::class, new class
            {
                public function startRecipient(string $businessId, string $conversationId, string $contactId, string $sequenceId, ?string $sourceRef = null): void
                {
                    RuleEngineTest::$bot[] = ['startRecipient', $sequenceId];
                }
            });
            $this->createTenant();
        }

        private function keywordRule(array $attrs = []): array
        {
            return array_merge([
                'name' => 'Pricing reply',
                'trigger_type' => 'new-message',
                'filter_conditions' => ['groups' => [['id' => 'g1', 'conditions' => [
                    ['id' => 'c1', 'type' => 'incoming-message', 'value' => ['keywords' => ['price'], 'matchingMethod' => 'contains']],
                ]]]],
                'action_type' => 'send-message',
                'action_config' => ['messageType' => 'text', 'text' => 'Our plans start at 499.'],
                'is_active' => true,
            ], $attrs);
        }

        private function inbound(string $text, string $waId = '919800000001'): Message
        {
            $msg = $this->makeInbound($this->makeContactOnce($waId), $text);
            (new HandleInboundAutomation)->handle(new InboundMessageReceived($msg));

            return $msg;
        }

        private array $contacts = [];

        private function makeContactOnce(string $waId)
        {
            return $this->contacts[$waId] ??= $this->makeContact($waId);
        }

        private function sentTexts(): array
        {
            return array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'));
        }

        public function test_keyword_rule_replies_to_inbound_message(): void
        {
            $res = $this->postJson('/api/v1/rules', $this->keywordRule(), $this->authHeaders())->assertCreated();
            $ruleId = $res->json('data.id');

            $this->inbound('What is the PRICE?');

            $texts = $this->sentTexts();
            $this->assertCount(1, $texts);
            $this->assertSame('Our plans start at 499.', $texts[0][2]);
            $this->assertSame('bot', $texts[0][3]);
            $this->assertContains(['handleInbound', Message::query()->withoutGlobalScopes()->where('direction', 'inbound')->value('id')], self::$bot);

            $rule = AutomationRule::withoutGlobalScopes()->find($ruleId);
            $this->assertSame(1, $rule->execution_count);
            $this->assertNotNull($rule->last_executed_at);
            $this->assertSame(1, app(AutomationUsageService::class)->count($this->business->id));

            // Non-matching message → no reply.
            $this->inbound('hello there');
            $this->assertCount(1, $this->sentTexts());
        }

        public function test_monthly_trigger_limit_stops_rules(): void
        {
            $this->postJson('/api/v1/rules', $this->keywordRule(), $this->authHeaders())->assertCreated();
            self::$limit = 0;
            $this->inbound('price please');
            $this->assertCount(0, $this->sentTexts());
        }

        public function test_start_chatbot_rule_runs_before_bot_and_stops_pipeline(): void
        {
            $this->postJson('/api/v1/rules', $this->keywordRule([
                'name' => 'Menu bot', 'action_type' => 'start-chatbot', 'action_config' => ['flow_id' => 'flow-1'],
                'filter_conditions' => ['groups' => [['conditions' => [['type' => 'incoming-message', 'value' => ['keywords' => ['menu'], 'matchingMethod' => 'exact']]]]]],
            ]), $this->authHeaders())->assertCreated();
            $this->postJson('/api/v1/rules', $this->keywordRule(['name' => 'Any', 'filter_conditions' => ['match' => 'any']]), $this->authHeaders())->assertCreated();

            $this->inbound('menu');

            $this->assertSame([['startSession', 'flow-1']], self::$bot);
            $this->assertCount(0, $this->sentTexts());
        }

        public function test_toggle_duplicate_update_delete(): void
        {
            $id = $this->postJson('/api/v1/rules', $this->keywordRule(['is_active' => false]), $this->authHeaders())->json('data.id');

            $this->postJson('/api/v1/rules', $this->keywordRule(['name' => '  Pricing   reply ']), $this->authHeaders())
                ->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_RULE_NAME');

            $this->patchJson("/api/v1/rules/{$id}/toggle", ['is_active' => true], $this->authHeaders())
                ->assertOk()->assertJsonPath('data.is_active', true);
            $this->patchJson("/api/v1/rules/{$id}/toggle", [], $this->authHeaders())->assertStatus(422);

            $copy = $this->postJson("/api/v1/rules/{$id}/duplicate", [], $this->authHeaders())->assertCreated();
            $copy->assertJsonPath('data.name', 'Copy of Pricing reply')
                ->assertJsonPath('data.action_config.text', 'Our plans start at 499.')
                ->assertJsonPath('data.execution_count', 0)
                ->assertJsonPath('data.built_in', false);
            $this->postJson('/api/v1/rules/'.$copy->json('data.id').'/duplicate', [], $this->authHeaders())
                ->assertJsonPath('data.name', 'Copy of Pricing reply 1');

            $this->patchJson("/api/v1/rules/{$id}", ['name' => 'Renamed', 'action_type' => 'nope'], $this->authHeaders())->assertStatus(422);
            $this->patchJson("/api/v1/rules/{$id}", ['name' => 'Renamed'], $this->authHeaders())->assertOk()->assertJsonPath('data.name', 'Renamed');
            $this->getJson("/api/v1/rules/{$id}", $this->authHeaders())->assertOk()->assertJsonPath('data.name', 'Renamed');

            $this->deleteJson("/api/v1/rules/{$id}", [], $this->authHeaders())->assertOk();
            $this->getJson("/api/v1/rules/{$id}", $this->authHeaders())->assertNotFound();

            $this->postJson('/api/v1/rules', $this->keywordRule(['name' => 'Attr', 'trigger_type' => 'attribute-changed']), $this->authHeaders())
                ->assertStatus(422);
        }

        public function test_built_in_rules_are_provisioned_and_locked(): void
        {
            $list = $this->getJson('/api/v1/rules', $this->authHeaders())->assertOk();
            $list->assertJsonPath('pagination.total', 2);
            $builtIns = collect($list->json('data'));
            $this->assertEqualsCanonicalizing(['Welcome Message', 'Out of Office'], $builtIns->pluck('name')->all());
            $this->assertTrue($builtIns->every(fn ($r) => $r['built_in'] === true && $r['is_active'] === false));

            // Idempotent: listing again and running the seeder create nothing new.
            $this->getJson('/api/v1/rules', $this->authHeaders())->assertJsonPath('pagination.total', 2);
            $this->seed(BuiltInRuleSeeder::class);
            $this->assertSame(2, AutomationRule::withoutGlobalScopes()->where('business_id', $this->business->id)->count());

            $welcome = $builtIns->firstWhere('name', 'Welcome Message');
            $this->deleteJson("/api/v1/rules/{$welcome['id']}", [], $this->authHeaders())->assertStatus(400);
            $this->patchJson("/api/v1/rules/{$welcome['id']}", ['name' => 'Hijack'], $this->authHeaders())->assertStatus(400);
            $this->patchJson("/api/v1/rules/{$welcome['id']}", ['action_config' => ['messageType' => 'text', 'text' => 'Welcome!'], 'is_active' => true], $this->authHeaders())
                ->assertOk()->assertJsonPath('data.is_active', true);

            // A keyword rule matching the first message keeps the welcome quiet…
            $this->postJson('/api/v1/rules', $this->keywordRule(), $this->authHeaders())->assertCreated();
            $this->inbound('price?', '919800000002');
            $this->assertSame(['Our plans start at 499.'], array_column($this->sentTexts(), 2));

            // …a plain first message gets the welcome (no business hours configured = open)…
            self::$sent = [];
            $this->inbound('hi', '919800000003');
            $this->assertSame(['Welcome!'], array_column($this->sentTexts(), 2));

            // …and the second message of that chat does not.
            self::$sent = [];
            $this->inbound('anyone?', '919800000003');
            $this->assertSame([], $this->sentTexts());
        }

        public function test_ai_agent_mode_answers_and_skips_rules(): void
        {
            config(['services.anthropic.key' => 'test-key']);
            $this->putJson('/api/v1/ai/agent/knowledge', ['content' => 'We sell shoes.', 'fileName' => 'kb.md'], $this->authHeaders())->assertOk();
            $this->postJson('/api/v1/rules', $this->keywordRule(['filter_conditions' => ['match' => 'any']]), $this->authHeaders())->assertCreated();

            $msg = $this->makeInbound($this->makeContactOnce('919800000001'), 'do you sell boots?');
            $this->inTenant(fn () => Conversation::query()->whereKey($msg->conversation_id)->update(['ai_agent_active' => true]));
            self::$claudeReply = 'Yes, **boots** too.';
            (new HandleInboundAutomation)->handle(new InboundMessageReceived($msg));

            $texts = $this->sentTexts();
            $this->assertCount(1, $texts);
            $this->assertSame('Yes, *boots* too.', $texts[0][2]);
            $this->assertSame('ai', $texts[0][3]);

            // "talk to a human" hands off.
            $msg2 = $this->makeInbound($this->makeContactOnce('919800000001'), 'I want to talk to a human');
            (new HandleInboundAutomation)->handle(new InboundMessageReceived($msg2));
            $this->assertFalse((bool) Conversation::withoutGlobalScopes()->find($msg->conversation_id)->ai_agent_active);
            $this->assertCount(1, $this->sentTexts());
        }

        public function test_customer_unresponsive_follow_up_and_cancellation(): void
        {
            $this->postJson('/api/v1/rules', [
                'name' => 'Nudge', 'trigger_type' => 'customer-is-unresponsive', 'action_type' => 'send-message',
                'action_config' => ['text' => 'Still there?'], 'is_active' => true,
            ], $this->authHeaders())->assertCreated();

            $msg = $this->makeInbound($this->makeContactOnce('919800000001'), 'hi');
            $conversation = Conversation::withoutGlobalScopes()->find($msg->conversation_id);

            // Customer replies before the delay → cancelled.
            $this->travel(-1)->minutes();
            $outgoing = $this->inTenant(fn () => app(\App\Services\Inbox\OutboundMessageService::class)->sendText($conversation, 'How can I help?', $this->user, 'user'));
            $this->travelBack();
            $this->inTenant(function () use ($conversation, $outgoing) {
                $job = new CustomerUnresponsiveJob;
                $job->forceFill([
                    'rule_id' => AutomationRule::query()->value('id'), 'conversation_id' => $conversation->id,
                    'contact_id' => $conversation->contact_id, 'outgoing_message_id' => $outgoing->id,
                    'outgoing_message_sent_at' => now()->subMinute(), 'status' => 'pending',
                ])->save();
            });
            $this->inbound('ok', '919800000001');
            $this->assertSame('cancelled', CustomerUnresponsiveJob::withoutGlobalScopes()->value('status'));

            // A fresh agent message with no reply → the (sync-queued) follow-up runs once.
            CustomerUnresponsiveJob::withoutGlobalScopes()->delete();
            self::$sent = [];
            $outgoing2 = $this->inTenant(fn () => app(\App\Services\Inbox\OutboundMessageService::class)->sendText($conversation, 'Anything else?', $this->user, 'user'));
            $outgoing2->forceFill(['created_at' => now()->addSecond(), 'sent_at' => now()->addSecond()])->save();
            self::$sent = [];
            event(new \App\Events\Domain\MessageStatusUpdated($outgoing2, 'sent'));
            event(new \App\Events\Domain\MessageStatusUpdated($outgoing2, 'delivered'));

            $this->assertSame(['Still there?'], array_column($this->sentTexts(), 2));
            $this->assertSame('executed', CustomerUnresponsiveJob::withoutGlobalScopes()->value('status'));
            $this->assertSame(1, CustomerUnresponsiveJob::withoutGlobalScopes()->count());
        }

        public function test_route_chat_and_sequence_actions(): void
        {
            $this->postJson('/api/v1/rules', $this->keywordRule([
                'name' => 'Route', 'action_type' => 'route-chat', 'action_config' => ['assignee_id' => $this->user->id],
            ]), $this->authHeaders())->assertCreated();
            $this->postJson('/api/v1/rules', $this->keywordRule([
                'name' => 'Seq', 'action_type' => 'start-sequence', 'action_config' => ['sequence_id' => 'seq-1'],
            ]), $this->authHeaders())->assertCreated();

            $msg = $this->inbound('price?');
            $this->assertSame($this->user->id, Conversation::withoutGlobalScopes()->find($msg->conversation_id)->assignee_id);
            $this->assertContains(['endActiveSession', 'handed_off'], self::$bot);
            $this->assertContains(['startRecipient', 'seq-1'], self::$bot);
        }
    }
}
