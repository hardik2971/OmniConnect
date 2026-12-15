<?php

namespace Tests\Feature\Core;

use App\Models\AdLead;
use App\Models\Call;
use App\Models\Campaign;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Product;
use App\Models\ShopifyOrder;
use App\Models\WhatsappFlow;
use App\Models\WhatsappFlowSubmission;
use App\Support\Tenant;

/** Ad leads, form answers, self-answering canned responses, call history and sharing into chats, from Meta's real payloads. */
class LeadsFormsAndRepliesTest extends CoreTestCase
{
    private function inTenant(callable $fn): mixed
    {
        return Tenant::run($this->business->id, $fn);
    }

    private function write(string $wamid, array $message, string $from = '919876543210', string $name = 'Asha'): void
    {
        $this->webhook($this->inboundPayload($from, $wamid, $message, $name))->assertOk();
        $this->app['auth']->forgetGuards();
    }

    private function texts(): array
    {
        return array_values(array_filter(array_map(fn ($c) => $c['body']['text']['body'] ?? null, $this->graphCalls)));
    }

    private function form(): WhatsappFlow
    {
        $id = $this->api()->postJson('/api/v1/whatsapp-flows', ['name' => 'Visit', 'category' => 'Other', 'screens' => [
            ['title' => 'You', 'button_label' => 'Send', 'fields' => [['type' => 'short-answer', 'label' => 'Full name', 'required' => true]]],
        ]])->assertCreated()->json('data.id');
        $this->inTenant(fn () => WhatsappFlow::find($id)->forceFill(['status' => WhatsappFlow::PUBLISHED, 'meta_flow_id' => '777', 'meta_entry_screen_id' => 'SCREEN_A'])->save());

        return $this->inTenant(fn () => WhatsappFlow::find($id));
    }

    public function test_a_chat_from_an_ad_becomes_a_lead(): void
    {
        $this->createTenant();
        $this->write('w1', ['type' => 'text', 'text' => ['body' => 'Is this available?'], 'referral' => [
            'source_type' => 'ad', 'source_id' => '1200', 'source_url' => 'https://fb.me/x', 'headline' => '=Diwali offer', 'body' => 'Half price', 'media_type' => 'image', 'image_url' => 'https://cdn.test/a.jpg', 'ctwa_clid' => 'clid',
        ]]);
        $this->write('w2', ['type' => 'text', 'text' => ['body' => 'hi'], 'referral' => ['source_type' => 'post', 'source_url' => 'javascript:alert(1)', 'headline' => 'Post']], '919876500000', 'Ravi');
        $this->write('w3', ['type' => 'text', 'text' => ['body' => 'no ad here']]);

        $this->api()->getJson('/api/v1/leads')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->api()->getJson('/api/v1/leads?search=diwali')->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.contact_name', 'Asha')->assertJsonPath('data.0.contact_phone', '+919876543210')->assertJsonPath('data.0.source_id', '1200');
        $this->assertNull($this->inTenant(fn () => AdLead::where('source_type', 'post')->first()->source_url));
        $today = now('Asia/Kolkata')->toDateString();
        $this->api()->getJson("/api/v1/leads?from={$today}&to={$today}")->assertJsonPath('pagination.total', 2);
        $this->api()->getJson('/api/v1/leads?to=2020-01-01')->assertJsonPath('pagination.total', 0);

        $csv = $this->api()->get('/api/v1/leads/export')->assertOk()->getContent();
        $this->assertStringContainsString("'=Diwali offer", $csv); // not run as a formula by a spreadsheet
        $this->assertStringContainsString('+919876543210', $csv);

        $conversation = $this->api()->getJson('/api/v1/leads?search=diwali')->json('data.0.conversation_id');
        $shown = collect($this->api()->getJson("/api/v1/conversations/{$conversation}/messages")->json('data'))->first(fn ($m) => $m['referral']);
        $this->assertSame('=Diwali offer', $shown['referral']['headline']);

        $this->app['auth']->forgetGuards();
        $this->createTenant();
        $this->api()->getJson('/api/v1/leads')->assertJsonPath('pagination.total', 0);
        $this->app['auth']->forgetGuards();
        $this->createTenant(['template_manager']);
        $this->api()->getJson('/api/v1/leads')->assertForbidden();
    }

    public function test_form_is_sent_answered_listed_and_tested(): void
    {
        $this->createTenant();
        $form = $this->form();
        $this->write('w1', ['type' => 'text', 'text' => ['body' => 'hello']]);
        $conversation = $this->inTenant(fn () => Conversation::first()->id);

        $this->api()->postJson("/api/v1/conversations/{$conversation}/send-form", ['whatsapp_flow_id' => $form->id, 'body' => 'Please fill this', 'button_text' => 'Fill in'])->assertCreated();
        $sent = end($this->graphCalls)['body']['interactive'];
        $this->assertSame(['flow', '777', 'Fill in'], [$sent['type'], $sent['action']['parameters']['flow_id'], $sent['action']['parameters']['flow_cta']]);
        $token = $sent['action']['parameters']['flow_token'];

        $answer = fn (string $t, string $name, array $extra = []) => ['type' => 'interactive', 'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => [
            'name' => 'flow', 'body' => 'Sent', 'response_json' => json_encode(['full_name' => $name, 'flow_token' => $t]),
        ]]] + $extra;
        $this->write('w2', $answer($token, 'Asha Rao'));
        // A token we can't read: the form is found through the message being answered.
        $this->write('w3', $answer('unused', 'Asha R', ['context' => ['id' => $this->inTenant(fn () => Message::where('direction', 'outbound')->where('type', 'interactive')->first()->wamid)]]));

        $this->api()->postJson("/api/v1/whatsapp-flows/{$form->id}/test", ['phone' => '+91 98765 43210', 'body' => 'Test'])->assertOk();
        $this->write('w4', $answer(end($this->graphCalls)['body']['interactive']['action']['parameters']['flow_token'], 'Tester'));
        $this->api()->postJson("/api/v1/whatsapp-flows/{$form->id}/test", ['phone' => '+919000000001', 'body' => 'Test'])->assertStatus(422)->assertJsonValidationErrors('phone');

        $list = $this->api()->getJson("/api/v1/whatsapp-flows/{$form->id}/submissions")->assertOk()->assertJsonPath('pagination.total', 2);
        $this->assertEqualsCanonicalizing(['Asha Rao', 'Asha R'], array_column(array_column($list->json('data'), 'answers'), 'full_name'));
        $this->assertArrayNotHasKey('flow_token', $list->json('data.0.answers'));
        $this->api()->getJson("/api/v1/whatsapp-flows/{$form->id}/submissions?include_test=1")->assertJsonPath('pagination.total', 3);
        $this->assertSame(3, $this->inTenant(fn () => WhatsappFlowSubmission::count()));
        $this->api()->getJson('/api/v1/whatsapp-flows')->assertJsonPath('data.0.submissions_count', 2);
        $csv = $this->api()->get("/api/v1/whatsapp-flows/{$form->id}/submissions/export")->assertOk()->getContent();
        $this->assertStringContainsString('full_name', $csv);
        $this->assertStringContainsString('Asha Rao', $csv);

        $this->api()->postJson("/api/v1/whatsapp-flows/{$form->id}/duplicate")->assertCreated()->assertJsonPath('data.name', 'Visit (copy)')->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.screens.0.fields.0.label', 'Full name');
        $copy = $this->api()->postJson("/api/v1/whatsapp-flows/{$form->id}/duplicate")->assertCreated()->assertJsonPath('data.name', 'Visit (copy 2)')->json('data.id');
        $this->api()->postJson("/api/v1/conversations/{$conversation}/send-form", ['whatsapp_flow_id' => $copy, 'body' => 'x'])->assertStatus(422);
    }

    public function test_product_is_sent_as_a_card_or_as_text(): void
    {
        $this->createTenant();
        $this->write('w1', ['type' => 'text', 'text' => ['body' => 'hello']]);
        $conversation = $this->inTenant(fn () => Conversation::first()->id);
        $product = $this->inTenant(fn () => Product::create(['name' => 'Oak lamp', 'price' => 1200, 'currency' => 'INR', 'description' => 'Warm light', 'is_active' => true]));
        $url = "/api/v1/conversations/{$conversation}/send-product";

        $this->api()->postJson($url, ['product_id' => $product->id, 'note' => 'As discussed'])->assertCreated();
        $this->assertSame("As discussed\n*Oak lamp*\nINR 1,200.00\nWarm light", end($this->graphCalls)['body']['text']['body']);

        $this->business->forceFill(['catalog_id' => '55'])->save();
        $this->inTenant(fn () => $product->forceFill(['meta_synced_at' => now()])->save());
        $this->api()->postJson($url, ['product_id' => $product->id])->assertCreated();
        $card = end($this->graphCalls)['body']['interactive'];
        $this->assertSame(['product', '55'], [$card['type'], $card['action']['catalog_id']]);
        $this->assertArrayNotHasKey('body', $card);

        $this->inTenant(fn () => $product->forceFill(['is_active' => false])->save());
        $this->api()->postJson($url, ['product_id' => $product->id])->assertNotFound();
    }

    public function test_canned_response_answers_by_itself_only_when_nobody_else_does(): void
    {
        $this->createTenant();
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save(); // without a plan or trial, automations are off
        $make = fn (array $d) => $this->api()->postJson('/api/v1/canned-responses', $d + ['title' => uniqid('t'), 'body' => 'We open at 9, {{name}}.']);
        $make(['auto_reply' => true])->assertStatus(422)->assertJsonValidationErrors('trigger_keywords');
        $make(['auto_reply' => true, 'trigger_keywords' => ['hours'], 'match_type' => 'nope'])->assertStatus(422);
        $id = $make(['auto_reply' => true, 'trigger_keywords' => ['opening hours'], 'match_type' => 'contains'])->assertCreated()
            ->assertJsonPath('data.auto_reply', true)->json('data.id');
        $this->api()->patchJson("/api/v1/canned-responses/{$id}", ['trigger_keywords' => []])->assertStatus(422);

        $this->write('w1', ['type' => 'text', 'text' => ['body' => 'What are your Opening Hours?']]);
        $this->assertSame(['We open at 9, Asha.'], $this->texts());
        $this->write('w2', ['type' => 'text', 'text' => ['body' => 'thanks']]);
        $this->assertCount(1, $this->texts());
        $this->api()->getJson("/api/v1/canned-responses/{$id}")->assertJsonPath('data.usage_count', 1);

        // Paused, then a chat a person has taken: silent.
        $this->api()->patchJson("/api/v1/canned-responses/{$id}", ['is_active' => false])->assertOk();
        $this->write('w3', ['type' => 'text', 'text' => ['body' => 'opening hours']]);
        $this->api()->patchJson("/api/v1/canned-responses/{$id}", ['is_active' => true])->assertOk();
        $this->inTenant(fn () => Conversation::first()->forceFill(['assignee_id' => $this->owner->id])->save());
        $this->write('w4', ['type' => 'text', 'text' => ['body' => 'opening hours']]);
        $this->assertCount(1, $this->texts());

        // A rule that replies wins.
        $this->inTenant(fn () => Conversation::first()->forceFill(['assignee_id' => null])->save());
        $this->api()->postJson('/api/v1/rules', [
            'name' => 'Hours', 'trigger_type' => 'new-message', 'action_type' => 'send-message', 'is_active' => true,
            'filter_conditions' => ['groups' => [['id' => 'g1', 'conditions' => [['id' => 'c1', 'type' => 'incoming-message', 'value' => ['keywords' => ['hours'], 'matchingMethod' => 'contains']]]]], 'totalConditions' => 1],
            'action_config' => ['messageType' => 'text', 'text' => 'From the rule'],
        ])->assertCreated();
        $this->write('w5', ['type' => 'text', 'text' => ['body' => 'opening hours']]);
        $this->assertSame(['We open at 9, Asha.', 'From the rule'], $this->texts());
    }

    public function test_call_filters_export_and_end_reason(): void
    {
        $this->createTenant();
        $this->write('w1', ['type' => 'text', 'text' => ['body' => 'hello']]);
        $this->inTenant(function () {
            $c = Conversation::first();
            foreach ([['ended', '2026-03-10 20:00:00'], ['missed', '2026-03-12 08:00:00']] as $i => [$status, $at]) { // 20:00 UTC is already the 11th in Kolkata
                (new Call)->forceFill(['conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'direction' => 'incoming', 'status' => $status, 'meta_call_id' => "c{$i}",
                    'end_reason' => $status === 'ended' ? 'customer_hangup' : 'no_answer', 'duration_seconds' => 65, 'created_at' => $at])->save();
            }
        });
        $this->api()->getJson('/api/v1/calling/calls?from=2026-03-11&to=2026-03-11')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.end_reason', 'customer_hangup');
        $this->api()->getJson('/api/v1/calling/calls?to=2026-03-12')->assertJsonPath('pagination.total', 2);
        $csv = $this->api()->get('/api/v1/calling/calls/export?status=missed')->assertOk()->getContent();
        $this->assertSame(2, substr_count(trim($csv), "\n") + 1);
        $this->assertStringContainsString('no_answer', $csv);
    }

    public function test_campaign_delete_product_stock_and_order_filters(): void
    {
        $this->createTenant();
        $campaign = fn (string $status) => $this->inTenant(function () use ($status) {
            $c = new Campaign;
            $c->forceFill(['name' => $status, 'status' => $status])->save();

            return $c->id;
        });
        foreach (['sent' => 200, 'failed' => 200, 'cancelled' => 200, 'draft' => 200] as $status => $code) {
            $this->api()->deleteJson('/api/v1/campaigns/'.$campaign($status))->assertStatus($code);
        }
        $sending = $campaign('sending');
        $this->assertGreaterThanOrEqual(400, $this->api()->deleteJson("/api/v1/campaigns/{$sending}")->status());
        $this->assertNotNull($this->inTenant(fn () => Campaign::find($sending)));

        $this->inTenant(function () {
            foreach (['Many' => 50, 'Few' => 3, 'None' => 0, 'Untracked' => null] as $name => $stock) {
                Product::create(['name' => $name, 'price' => 10, 'stock' => $stock]);
            }
            Product::create(['name' => 'Off', 'price' => 10, 'stock' => 9, 'availability' => 'out_of_stock']);
            foreach ([['1', 'paid', null], ['2', 'paid', 'fulfilled'], ['3', 'pending', null]] as [$id, $money, $ship]) {
                ShopifyOrder::create(['shop_domain' => 'a.myshopify.com', 'shopify_order_id' => $id, 'order_number' => "#{$id}", 'email' => "buyer{$id}@example.com", 'financial_status' => $money, 'fulfillment_status' => $ship]);
            }
        });
        foreach (['in_stock' => ['Few', 'Many', 'Untracked'], 'low_stock' => ['Few'], 'out_of_stock' => ['None', 'Off'], 'untracked' => ['Untracked']] as $filter => $names) {
            $this->assertEqualsCanonicalizing($names, array_column($this->api()->getJson("/api/v1/products?inventory={$filter}")->assertOk()->json('data'), 'name'), $filter);
        }
        $orders = fn (string $q) => array_column($this->api()->getJson('/api/v1/connectors/shopify/orders?'.$q)->assertOk()->json('data'), 'order_number');
        $this->assertEqualsCanonicalizing(['#1', '#3'], $orders('fulfillment_status=unfulfilled'));
        $this->assertSame(['#2'], $orders('fulfillment_status=fulfilled'));
        $this->assertSame(['#1'], $orders('financial_status=paid&fulfillment_status=unfulfilled'));
        $this->assertSame(['#3'], $orders('search=buyer3'));
    }
}
