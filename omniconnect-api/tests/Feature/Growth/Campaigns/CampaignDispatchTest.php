<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Events\Domain\InboundMessageReceived;
use App\Events\Domain\MessageStatusUpdated;
use App\Jobs\Campaigns\DispatchCampaign;
use App\Jobs\Campaigns\SendCampaignChunk;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Message;
use App\Services\Campaigns\CampaignService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Growth\GrowthTestCase;

class CampaignDispatchTest extends GrowthTestCase
{
    private function makeContacts(int $n): array
    {
        $rows = [];
        $now = now()->format('Y-m-d H:i:s');
        for ($i = 0; $i < $n; $i++) {
            $wa = '9198'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $rows[] = [
                'id' => (string) Str::uuid(), 'business_id' => $this->business->id, 'name' => "C$i",
                'country_code' => '91', 'phone' => substr($wa, 2), 'wa_id' => $wa,
                'allow_campaign' => true, 'is_blocked' => false, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        Contact::query()->insert($rows);

        return array_column($rows, 'id');
    }

    private function createCampaign(array $overrides = []): array
    {
        $template = $this->makeTemplate('promo', ['components' => [
            ['type' => 'BODY', 'text' => 'Hi {{1}}, use {{2}}', 'example' => ['body_text' => [['Asha', 'CODE10']]]],
        ]]);

        $res = $this->postJson('/api/v1/campaigns', array_merge([
            'name' => 'Diwali  blast',
            'audience_type' => 'all_contacts',
            'reach_method' => 'template',
            'message_template_id' => $template->id,
            'template_variables' => ['body' => ['{{contact.name}}', 'SAVE20']],
        ], $overrides), $this->authHeaders());
        $res->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.name', 'Diwali blast');

        return [$res->json('data.id'), $template];
    }

    public function test_send_now_splits_recipients_into_chunks_of_70(): void
    {
        $this->createTenant();
        $this->makeContacts(150);
        [$id] = $this->createCampaign();

        Queue::fake();
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'sending')->assertJsonPath('data.total_recipients', 150);
        Queue::assertPushed(DispatchCampaign::class, 1);

        // Run the dispatcher: it claims the recipients and fans out delayed chunk jobs.
        (new DispatchCampaign($this->business->id, $id))->handle(app(\App\Services\Campaigns\CampaignDispatcher::class));

        Queue::assertPushed(SendCampaignChunk::class, 3);
        $chunks = Queue::pushed(SendCampaignChunk::class)->sortBy('chunkIndex')->values();
        $this->assertSame([70, 70, 10], $chunks->map(fn ($j) => count($j->recipientIds))->all());
        $this->assertNull($chunks[0]->delay);
        $this->assertNotNull($chunks[1]->delay);
        $this->assertNotNull($chunks[2]->delay);
        $this->assertSame(150, $this->inTenant(fn () => CampaignContact::query()->where('status', 'queued')->count()));
    }

    public function test_send_now_sends_templates_through_outbound_service_and_completes(): void
    {
        $this->createTenant();
        $this->makeContacts(3);
        $this->makeContact('919811111111', ['allow_campaign' => false]); // opted out → excluded
        $this->makeContact('919822222222', ['is_blocked' => true]);      // blocked → excluded
        $this->makeContact('12', []);                                    // invalid number → excluded
        [$id] = $this->createCampaign();

        $this->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'all_contacts'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.audience_total', 6)->assertJsonPath('data.eligible_count', 3);

        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();

        $sends = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'));
        $this->assertCount(3, $sends);
        $this->assertSame('campaign', $sends[0][4]);
        $this->assertSame('body', $sends[0][3][0]['type']);
        $this->assertStringStartsWith('C', $sends[0][3][0]['parameters'][0]['text']); // {{contact.name}} resolved
        $this->assertSame('SAVE20', $sends[0][3][0]['parameters'][1]['text']);

        $this->inTenant(function () use ($id) {
            $campaign = Campaign::query()->find($id);
            $this->assertSame('sent', $campaign->status);
            $this->assertSame(3, $campaign->sent_count);
            $rows = CampaignContact::query()->where('campaign_id', $id)->get();
            $this->assertCount(3, $rows);
            foreach ($rows as $row) {
                $this->assertSame('sent', $row->status);
                $message = Message::query()->find($row->message_id);
                $this->assertNotNull($message);
                $this->assertSame($message->wamid, $row->meta_message_id);
                $this->assertSame('campaign', $message->sender_type);
            }
        });

        $this->getJson("/api/v1/campaigns/{$id}/recipients?group=sent", $this->authHeaders())
            ->assertOk()->assertJsonPath('data.counts.sent', 3)->assertJsonCount(3, 'data.recipients');
        $this->getJson('/api/v1/campaigns', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.sent_count', 3);
        $this->getJson('/api/v1/campaigns/overview/stats', $this->authHeaders())->assertOk()->assertJsonPath('data.counters.sent', 3);
        $this->getJson('/api/v1/campaigns/overview/limits', $this->authHeaders())->assertOk()->assertJsonPath('data.daily_limit.used', 3);
        $this->get('/api/v1/campaigns/export', $this->authHeaders())->assertOk()->assertHeader('content-type', 'text/csv; charset=utf-8');
    }

    public function test_status_listener_syncs_recipient_and_counters(): void
    {
        $this->createTenant();
        $this->makeContacts(2);
        [$id] = $this->createCampaign();
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();

        [$row, $message] = $this->inTenant(function () use ($id) {
            $row = CampaignContact::query()->where('campaign_id', $id)->first();

            return [$row, Message::query()->find($row->message_id)];
        });

        $message->forceFill(['status' => 'delivered', 'delivered_at' => now()])->save();
        event(new MessageStatusUpdated($message, 'delivered'));
        $message->forceFill(['status' => 'read', 'read_at' => now()])->save();
        event(new MessageStatusUpdated($message, 'read'));
        // A late "sent" must not move it backwards.
        event(new MessageStatusUpdated($message, 'sent'));

        $this->inTenant(function () use ($row, $id) {
            $fresh = CampaignContact::query()->find($row->id);
            $this->assertSame('read', $fresh->status);
            $this->assertNotNull($fresh->delivered_at);
            $this->assertNotNull($fresh->read_at);
            $campaign = Campaign::query()->find($id);
            $this->assertSame(1, $campaign->delivered_count);
            $this->assertSame(1, $campaign->read_count);
            $this->assertSame(2, $campaign->sent_count);
        });

        // Failure after acceptance moves the other recipient to failed.
        $other = $this->inTenant(fn () => CampaignContact::query()->where('campaign_id', $id)->whereKeyNot($row->id)->first());
        $otherMessage = $this->inTenant(fn () => Message::query()->find($other->message_id));
        $otherMessage->forceFill(['status' => 'failed', 'error_code' => '131026', 'error_message' => 'Undeliverable'])->save();
        event(new MessageStatusUpdated($otherMessage, 'failed'));
        $this->inTenant(function () use ($other, $id) {
            $this->assertSame('failed', CampaignContact::query()->find($other->id)->status);
            $this->assertSame('131026', CampaignContact::query()->find($other->id)->error_code);
            $this->assertSame(1, Campaign::query()->find($id)->failed_count);
        });

        // Replies are counted on read.
        $contact = $this->inTenant(fn () => Contact::query()->find($row->contact_id));
        $this->makeInbound($contact, 'thanks!');
        $this->getJson("/api/v1/campaigns/{$id}", $this->authHeaders())->assertOk()->assertJsonPath('data.replied_count', 1);

        // Resend the failed one.
        $this->postJson("/api/v1/campaigns/{$id}/recipients/{$other->contact_id}/resend", [], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'sent');
    }

    public function test_schedule_and_due_dispatch_and_role_gate(): void
    {
        $this->createTenant();
        $this->makeContacts(2);
        [$id] = $this->createCampaign();

        $this->postJson("/api/v1/campaigns/{$id}/schedule", ['scheduled_at' => now()->subMinute()->toIso8601String()], $this->authHeaders())
            ->assertStatus(400);
        $this->postJson("/api/v1/campaigns/{$id}/schedule", ['scheduled_at' => now()->addHour()->toIso8601String(), 'timezone' => 'Asia/Kolkata'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'scheduled');

        Queue::fake();
        $this->assertSame(0, CampaignService::dispatchDue());
        $this->travel(2)->hours();
        $this->assertSame(1, CampaignService::dispatchDue());
        Queue::assertPushed(DispatchCampaign::class, 1);
        $this->assertSame(0, CampaignService::dispatchDue());

        // An operator can read but not create campaigns.
        [, , $token] = $this->createTenant(['operator']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/campaigns', $this->authHeaders($token))->assertOk();
        $this->postJson('/api/v1/campaigns', ['name' => 'x'], $this->authHeaders($token))->assertForbidden();
    }

    public function test_inbound_reply_stops_drip_journeys(): void
    {
        $this->createTenant();
        $contact = $this->makeContact('919812345678');
        $template = $this->makeTemplate('step');

        $drip = $this->postJson('/api/v1/drips', [
            'name' => 'Onboarding',
            'messages' => [
                ['sort_order' => 1, 'message_template_id' => $template->id, 'delay_value' => 0, 'delay_unit' => 'minutes'],
                ['sort_order' => 2, 'message_template_id' => $template->id, 'delay_value' => 2, 'delay_unit' => 'days'],
            ],
        ], $this->authHeaders())->assertCreated()->json('data');
        $this->assertCount(2, $drip['messages']);

        $id = $this->postJson('/api/v1/campaigns', [
            'name' => 'Drip run', 'campaign_type' => 'drip', 'drip_id' => $drip['id'],
            'audience_type' => 'contact_list', 'contact_ids' => [$contact->id],
        ], $this->authHeaders())->assertCreated()->json('data.id');

        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();

        // Step 1 went out immediately (sync queue); step 2 is pending two days out.
        $this->assertCount(1, array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'));
        $this->inTenant(function () use ($id) {
            $recipient = \App\Models\DripRecipient::query()->where('campaign_id', $id)->first();
            $this->assertSame('active', $recipient->status);
            $this->assertSame(2, $recipient->current_step_order);
        });

        $inbound = $this->makeInbound($contact, 'stop');
        event(new InboundMessageReceived($inbound));

        $this->inTenant(function () use ($id) {
            $recipient = \App\Models\DripRecipient::query()->where('campaign_id', $id)->first();
            $this->assertSame('stopped', $recipient->status);
            $this->assertSame('customer_reply', $recipient->stop_reason);
            $this->assertSame('sent', Campaign::query()->find($id)->status);
        });
        $this->getJson("/api/v1/campaigns/{$id}/recipients", $this->authHeaders())->assertOk()
            ->assertJsonPath('data.is_drip', true)->assertJsonPath('data.counts.sent', 1);
    }
}
