<?php

namespace Tests\Feature\Growth\Automation;

use App\Events\Domain\InboundMessageReceived;
use App\Jobs\Sequences\SendSequenceStep;
use App\Listeners\Automation\HandleInboundAutomation;
use App\Models\AttributeKey;
use App\Models\AutomationRule;
use App\Models\GoogleConnection;
use App\Models\Sequence;
use App\Models\SequenceRecipient;
use App\Models\SequenceRecipientStep;
use App\Models\TextMaterial;
use App\Services\Bot\BotEngine;
use App\Services\Connectors\GoogleSheetsService;
use App\Services\Inbox\ConversationService;
use App\Services\Sequences\SequenceEngine;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * The Rules, Drips and Sequences screens' exact payloads (src/components/automations/rules-view.tsx,
 * drip-view.tsx) and the Google Sheets append used by the rule action and the bot node.
 */
class AutomationContractTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
    }

    /** What rules-view.tsx posts for "Message contains keywords → Send a message". */
    private function keywordRulePayload(array $over = []): array
    {
        return array_merge([
            'name' => 'Reply to pricing questions',
            'trigger_type' => 'new-message',
            'attribute_key_id' => null,
            'filter_conditions' => [
                'groups' => [['id' => 'g1', 'conditions' => [
                    ['id' => 'c-1a2b3c4d', 'type' => 'incoming-message', 'value' => ['keywords' => ['price', 'cost'], 'matchingMethod' => 'contains']],
                    ['id' => 'c-5e6f7a8b', 'type' => 'timestamp', 'value' => ['operator' => 'is-within', 'timePeriod' => 'working-hours']],
                ]]],
                'totalConditions' => 2,
            ],
            'action_type' => 'send-message',
            'action_config' => ['messageType' => 'text', 'text' => 'Plans start at 499, {{name}}.'],
            'is_active' => true,
        ], $over);
    }

    public function test_rule_create_list_edit_toggle_delete_with_front_payloads(): void
    {
        $created = $this->postJson('/api/v1/rules', $this->keywordRulePayload(), $this->authHeaders())->assertCreated();
        $id = $created->json('data.id');
        $created->assertJsonPath('data.trigger_type', 'new-message')
            ->assertJsonPath('data.action_type', 'send-message')
            ->assertJsonPath('data.action_config.text', 'Plans start at 499, {{name}}.')
            ->assertJsonPath('data.filter_conditions.groups.0.conditions.0.value.keywords', ['price', 'cost'])
            ->assertJsonPath('data.is_active', true);

        // The list renders trigger_type / filter_conditions / action_type / action_config / built_in / execution_count.
        $list = $this->getJson('/api/v1/rules?page=1&per_page=20', $this->authHeaders())->assertOk();
        $rows = collect($list->json('data'));
        $mine = $rows->firstWhere('id', $id);
        foreach (['trigger_type', 'filter_conditions', 'action_type', 'action_config', 'is_active', 'built_in', 'execution_count', 'last_executed_at', 'created_at'] as $key) {
            $this->assertArrayHasKey($key, $mine, "list row lacks {$key}");
        }
        // Seeded built-ins render with their trigger and action (the "empty When/Then" bug).
        $ooo = $rows->firstWhere('name', 'Out of Office');
        $this->assertTrue($ooo['built_in']);
        $this->assertSame('new-message', $ooo['trigger_type']);
        $this->assertSame('send-message', $ooo['action_type']);
        $this->assertNotEmpty($ooo['action_config']['text']);
        $this->assertSame('timestamp', $ooo['filter_conditions']['groups'][0]['conditions'][1]['type']);

        // Edit: the dialog re-sends the whole body.
        $this->patchJson("/api/v1/rules/{$id}", $this->keywordRulePayload([
            'name' => 'Pricing reply',
            'action_type' => 'route-chat',
            'action_config' => ['assignee_id' => $this->user->id, 'team_id' => '', 'override_existing_assignment' => true],
        ]), $this->authHeaders())->assertOk()
            ->assertJsonPath('data.name', 'Pricing reply')
            ->assertJsonPath('data.action_type', 'route-chat');

        // Toggle sends the target state.
        $this->patchJson("/api/v1/rules/{$id}/toggle", ['is_active' => false], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson("/api/v1/rules/{$id}/toggle", ['is_active' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', true);

        // Built-in: only the reply + on/off are sent.
        $this->patchJson("/api/v1/rules/{$ooo['id']}", [
            'action_config' => ['messageType' => 'text', 'text' => 'We are closed, back at 9.'],
            'is_active' => true,
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.action_config.text', 'We are closed, back at 9.');

        $this->deleteJson("/api/v1/rules/{$id}", [], $this->authHeaders())->assertOk();
        $this->assertNull(AutomationRule::withoutGlobalScopes()->find($id));
    }

    public function test_every_trigger_and_action_the_dialog_offers_is_accepted(): void
    {
        $attr = $this->inTenant(fn () => AttributeKey::create(['name' => 'plan']));
        $template = $this->makeTemplate('welcome_offer');
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Order tracking bot', 'is_active' => false], $this->authHeaders())->json('data.id');
        $seqText = $this->inTenant(fn () => TextMaterial::create(['title' => 'hello', 'content' => 'Hi']));
        $sequenceId = $this->postJson('/api/v1/sequences', [
            'name' => 'Follow up', 'stop_on_reply' => true, 'is_active' => true,
            'steps' => [['sort_order' => 1, 'is_enabled' => true, 'step_type' => 'text', 'text_material_id' => $seqText->id, 'delay_value' => 0, 'delay_unit' => 'minutes']],
        ], $this->authHeaders())->assertCreated()->json('data.id');

        $actions = [
            'send-message' => ['messageType' => 'text', 'text' => 'Hello'],
            'send-template-message' => ['message_template_id' => $template->id, 'template_variables' => ['1' => '{{name}}']],
            'start-chatbot' => ['flow_id' => $flowId],
            'start-ai-agent' => [],
            'route-chat' => ['assignee_id' => '', 'team_id' => '', 'override_existing_assignment' => false],
            'update-contact-attribute' => ['key' => 'plan', 'value' => 'gold'],
            'start-sequence' => ['sequence_id' => $sequenceId],
            'send-notification' => ['notification_material_id' => '00000000-0000-0000-0000-000000000000', 'only_if_unassigned' => true],
            'send-catalog' => ['catalog_id' => 'abc'],
            'send-payment-request' => ['amount' => 499, 'description' => 'Fee', 'message' => 'Pay {{name}}', 'kind' => 'payment_link', 'expiry_minutes' => 1440],
            'send-creem-payment-request' => ['amount' => 20, 'description' => '', 'message' => '', 'kind' => 'qr_code', 'expiry_minutes' => 60],
            'append-google-sheet' => ['spreadsheet_id' => 'https://docs.google.com/spreadsheets/d/abc123/edit', 'sheet_name' => 'Leads', 'columns' => [['name' => 'Name', 'value' => '{{name}}']]],
        ];
        $i = 0;
        foreach ($actions as $type => $config) {
            $this->postJson('/api/v1/rules', $this->keywordRulePayload(['name' => "Rule {$i}", 'action_type' => $type, 'action_config' => $config, 'is_active' => false]), $this->authHeaders())
                ->assertCreated()->assertJsonPath('data.action_type', $type);
            $i++;
        }

        $nonMessage = ['contact-attribute' => ['attribute' => 'plan', 'operator' => '=', 'value' => 'gold']];
        foreach (['attribute-added', 'attribute-changed', 'customer-is-unresponsive', 'payment-received'] as $trigger) {
            $this->postJson('/api/v1/rules', $this->keywordRulePayload([
                'name' => "Trigger {$trigger}",
                'trigger_type' => $trigger,
                'attribute_key_id' => in_array($trigger, ['attribute-added', 'attribute-changed'], true) ? $attr->id : null,
                'filter_conditions' => ['groups' => [['id' => 'g1', 'conditions' => [['id' => 'c1', 'type' => 'contact-attribute', 'value' => $nonMessage['contact-attribute']]]]], 'totalConditions' => 1],
                'is_active' => false,
            ]), $this->authHeaders())->assertCreated()->assertJsonPath('data.trigger_type', $trigger);
        }
        // A rule without conditions sends filter_conditions: null.
        $this->postJson('/api/v1/rules', $this->keywordRulePayload(['name' => 'Paid', 'trigger_type' => 'payment-received', 'filter_conditions' => null]), $this->authHeaders())->assertCreated();
    }

    public function test_google_sheet_rule_action_appends_a_row(): void
    {
        $this->inTenant(fn () => GoogleConnection::create(['google_email' => 'ops@example.com', 'access_token_encrypted' => 'ya29.token', 'expiry_date' => now()->addHour()]));
        Http::fake([
            'sheets.googleapis.com/*:append*' => Http::response(['updates' => ['updatedRange' => "'Lead list'!A2:B2", 'updatedRows' => 1, 'updatedCells' => 2]]),
            'sheets.googleapis.com/*' => Http::response(['values' => [['Name', 'Message']]]),
        ]);
        $this->app->instance(BotEngine::class, new class
        {
            public function handleInbound($m): bool
            {
                return false;
            }

            public function hasActiveSession($c): bool
            {
                return false;
            }
        });

        $this->postJson('/api/v1/rules', $this->keywordRulePayload([
            'filter_conditions' => ['groups' => [['id' => 'g1', 'conditions' => [['id' => 'c1', 'type' => 'incoming-message', 'value' => ['keywords' => ['price'], 'matchingMethod' => 'contains']]]]], 'totalConditions' => 1],
            'action_type' => 'append-google-sheet',
            'action_config' => [
                'spreadsheet_id' => 'https://docs.google.com/spreadsheets/d/abc123/edit#gid=0',
                'sheet_name' => 'Lead list',
                'columns' => [['name' => 'Name', 'value' => '{{name}}'], ['name' => 'Message', 'value' => '{{message}}']],
            ],
        ]), $this->authHeaders())->assertCreated();

        $msg = $this->makeInbound($this->makeContact('919800000001', ['name' => 'Asha']), 'what is the price?');
        (new HandleInboundAutomation)->handle(new InboundMessageReceived($msg));

        $append = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (HttpRequest $r) => str_contains($r->url(), ':append'));
        $this->assertNotNull($append, 'no append request was sent');
        $this->assertStringContainsString('/spreadsheets/abc123/values/'.rawurlencode("'Lead list'").':append', $append->url());
        $this->assertSame([['Asha', 'what is the price?']], $append['values']);
        $this->assertSame(1, AutomationRule::withoutGlobalScopes()->where('action_type', 'append-google-sheet')->value('execution_count'));
    }

    public function test_append_values_seeds_headers_on_an_empty_sheet(): void
    {
        $this->inTenant(fn () => GoogleConnection::create(['google_email' => 'ops@example.com', 'access_token_encrypted' => 'ya29.token', 'expiry_date' => now()->addHour()]));
        Http::fake([
            'sheets.googleapis.com/*:append*' => Http::response(['updates' => ['updatedRange' => 'Sheet1!A2:B2', 'updatedRows' => 1, 'updatedCells' => 2]]),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);

        $result = app(GoogleSheetsService::class)->appendValues($this->business->id, 'abc123', 'Sheet1', [['Asha', 42]], ['Name', 'Score']);

        $this->assertSame(1, $result['updated_rows']);
        $put = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (HttpRequest $r) => $r->method() === 'PUT');
        $this->assertNotNull($put, 'header row was not written');
        $this->assertSame([['Name', 'Score']], $put['values']);
        $append = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (HttpRequest $r) => str_contains($r->url(), ':append'));
        $this->assertSame([['Asha', '42']], $append['values']);
        $this->assertSame("'It''s'", GoogleSheetsService::quoteSheetName("It's"));
    }

    public function test_bot_google_sheet_node_appends_through_the_connector(): void
    {
        $this->inTenant(fn () => GoogleConnection::create(['google_email' => 'ops@example.com', 'access_token_encrypted' => 'ya29.token', 'expiry_date' => now()->addHour()]));
        Http::fake([
            'sheets.googleapis.com/*:append*' => Http::response(['updates' => ['updatedRows' => 1]]),
            'sheets.googleapis.com/*' => Http::response(['values' => [['Name']]]),
        ]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Sheet bot', 'is_active' => false], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            'nodes' => [[
                'client_id' => 'n1', 'node_type' => 'google_sheet', 'is_start_node' => true, 'position_x' => 0, 'position_y' => 0,
                'spreadsheet_id' => 'https://docs.google.com/spreadsheets/d/xyz789/edit', 'sheet_name' => 'Orders', 'data_action' => 'append',
                'row_values' => [['name' => 'Name', 'value' => '{{name}}']],
            ]],
            'edges' => [],
        ], $this->authHeaders())->assertOk();

        $contact = $this->makeContact('919800000002', ['name' => 'Ravi']);
        $conversation = $this->inTenant(fn () => app(ConversationService::class)->findOrCreateForContact($contact));
        app(BotEngine::class)->startSession($conversation, $flowId);

        $append = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (HttpRequest $r) => str_contains($r->url(), ':append'));
        $this->assertNotNull($append, 'the bot node did not append a row');
        $this->assertStringContainsString('/spreadsheets/xyz789/values/'.rawurlencode("'Orders'").':append', $append->url());
    }

    public function test_drip_create_edit_pause_with_front_payloads(): void
    {
        $t1 = $this->makeTemplate('drip_one');
        $t2 = $this->makeTemplate('drip_two');
        $payload = [
            'name' => 'New customer onboarding',
            'stop_on_reply' => true,
            'is_active' => true,
            'messages' => [
                ['sort_order' => 1, 'is_enabled' => true, 'template_variables' => ['1' => '{{contact.name}}'], 'delay_value' => 0, 'delay_unit' => 'minutes',
                    'send_between_start' => null, 'send_between_end' => null, 'days_of_week' => null, 'message_template_id' => $t1->id],
                ['sort_order' => 2, 'is_enabled' => true, 'template_variables' => null, 'delay_value' => 2, 'delay_unit' => 'days',
                    'send_between_start' => '09:00', 'send_between_end' => '18:00', 'days_of_week' => [1, 2, 3, 4, 5], 'message_template_id' => $t2->id],
            ],
        ];
        $res = $this->postJson('/api/v1/drips', $payload, $this->authHeaders())->assertCreated();
        $id = $res->json('data.id');
        $res->assertJsonPath('data.messages.1.delay_unit', 'days')->assertJsonPath('data.messages.0.message_template.name', 'drip_one');

        $list = $this->getJson('/api/v1/drips?page=1&per_page=20', $this->authHeaders())->assertOk();
        $this->assertCount(2, $list->json('data.0.messages'));
        $this->assertTrue($list->json('data.0.stop_on_reply'));

        // Edit keeps step ids (delivery history) and reorders.
        $show = $this->getJson("/api/v1/drips/{$id}", $this->authHeaders())->assertOk();
        $ids = array_column($show->json('data.messages'), 'id');
        $payload['messages'][0]['id'] = $ids[1];
        $payload['messages'][0]['message_template_id'] = $t2->id;
        $payload['messages'][1]['id'] = $ids[0];
        $payload['messages'][1]['message_template_id'] = $t1->id;
        $this->patchJson("/api/v1/drips/{$id}", $payload, $this->authHeaders())->assertOk()
            ->assertJsonPath('data.messages.0.id', $ids[1])
            ->assertJsonPath('data.messages.0.message_template_id', $t2->id);

        // Pause / resume from the list.
        $this->patchJson("/api/v1/drips/{$id}", ['is_active' => false], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson("/api/v1/drips/{$id}", ['is_active' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', true);

        // A template that isn't approved is refused with a clear message.
        $pending = $this->makeTemplate('not_yet', ['status' => 'PENDING']);
        $payload['messages'][0]['message_template_id'] = $pending->id;
        $this->patchJson("/api/v1/drips/{$id}", $payload, $this->authHeaders())->assertStatus(400)->assertJsonPath('message', 'Template "not_yet" is not approved for campaigns.');
    }

    public function test_sequence_create_edit_enroll_and_pause_with_front_payloads(): void
    {
        Queue::fake();
        $template = $this->makeTemplate('seq_tpl');
        // The editor creates a text material for typed text, then saves the step with its id.
        $text = $this->postJson('/api/v1/text-materials', ['title' => 'Follow up · step 1 · ab12', 'content' => 'How was your order?'], $this->authHeaders())
            ->assertCreated()->json('data.id');

        $payload = [
            'name' => 'Post-purchase follow up',
            'stop_on_reply' => true,
            'is_active' => true,
            'steps' => [
                ['sort_order' => 1, 'is_enabled' => true, 'template_variables' => null, 'delay_value' => 0, 'delay_unit' => 'minutes',
                    'send_between_start' => null, 'send_between_end' => null, 'days_of_week' => null,
                    'step_type' => 'text', 'text_material_id' => $text, 'message_template_id' => null, 'media_material_id' => null],
                ['sort_order' => 2, 'is_enabled' => true, 'template_variables' => ['1' => '{{contact.name}}'], 'delay_value' => 3, 'delay_unit' => 'days',
                    'send_between_start' => null, 'send_between_end' => null, 'days_of_week' => null,
                    'step_type' => 'template', 'text_material_id' => null, 'message_template_id' => $template->id, 'media_material_id' => null],
            ],
        ];
        $res = $this->postJson('/api/v1/sequences', $payload, $this->authHeaders())->assertCreated();
        $id = $res->json('data.id');
        $res->assertJsonPath('data.steps.0.text_material.id', $text)->assertJsonPath('data.steps.1.step_type', 'template');

        $payload['steps'][1]['delay_value'] = 5;
        $this->patchJson("/api/v1/sequences/{$id}", $payload, $this->authHeaders())->assertOk()->assertJsonPath('data.steps.1.delay_value', 5);

        // Enrol two contacts (one without a conversation yet).
        $a = $this->makeContact('919800000011', ['name' => 'A']);
        $b = $this->makeContact('919800000012', ['name' => 'B']);
        $this->makeInbound($a, 'hi');
        $this->postJson("/api/v1/sequences/{$id}/enroll", ['contact_ids' => [$a->id, $b->id]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.enrolled', 2)->assertJsonPath('message', '2 contacts enrolled.');
        $this->assertSame(2, SequenceRecipient::withoutGlobalScopes()->where('sequence_id', $id)->where('status', 'active')->count());
        Queue::assertPushed(SendSequenceStep::class, 2);

        // The list shows who is in the sequence.
        $this->getJson('/api/v1/sequences', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.0.enrolled_count', 2)->assertJsonPath('data.0.active_count', 2);

        // Pause: a due step is held (re-queued), not sent.
        $this->patchJson("/api/v1/sequences/{$id}", ['is_active' => false], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', false);
        $recipient = SequenceRecipient::withoutGlobalScopes()->where('contact_id', $a->id)->first();
        $delivery = SequenceRecipientStep::withoutGlobalScopes()->where('sequence_recipient_id', $recipient->id)->first();
        $delivery->forceFill(['scheduled_at' => now()->subMinute()])->save();
        self::$sent = [];
        $this->inTenant(fn () => app(SequenceEngine::class)->processStep($recipient->id, $delivery->sequence_step_id));
        $this->assertSame([], self::$sent);
        $this->assertSame('pending', $delivery->fresh()->status);
        $this->assertTrue($delivery->fresh()->scheduled_at->isFuture());

        // Paused sequences refuse enrolment with a clear message.
        $this->postJson("/api/v1/sequences/{$id}/enroll", ['contact_ids' => [$a->id]], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'This sequence is paused. Resume it before enrolling contacts.');

        // Resume: the held step sends.
        $this->patchJson("/api/v1/sequences/{$id}", ['is_active' => true], $this->authHeaders())->assertOk();
        $delivery->refresh()->forceFill(['scheduled_at' => now()->subMinute()])->save();
        $this->inTenant(fn () => app(SequenceEngine::class)->processStep($recipient->id, $delivery->sequence_step_id));
        $this->assertSame('sent', $delivery->fresh()->status);
        $this->assertTrue(Sequence::withoutGlobalScopes()->find($id)->is_active);
    }
}
