<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Core\CoreTestCase;

/** Campaigns on Telegram, SMS, Messenger and Instagram, and falling back from one channel to the next. */
class MultiChannelCampaignTest extends CoreTestCase
{
    private ChannelConnection $sms;

    private ChannelConnection $telegram;

    private ChannelConnection $messenger;

    /** @var array<int, array{0: string, 1: string, 2: array}> [service, to, body] */
    private array $out = [];

    /** WhatsApp numbers whose send fails, with the Meta error code. */
    private array $waErrors = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = $r->url();
            $body = json_decode($r->body(), true) ?: [];
            if (str_contains($url, 'api.twilio.com')) {
                parse_str($r->body(), $form);
                $this->out[] = ['sms', $form['To'] ?? '', $form];

                return Http::response(['sid' => 'SM'.count($this->out)]);
            }
            if (str_contains($url, 'api.telegram.org')) {
                $this->out[] = ['telegram', (string) ($body['chat_id'] ?? ''), $body];

                return Http::response(['ok' => true, 'result' => ['message_id' => count($this->out)]]);
            }
            if (str_contains($url, '111222333/messages')) {
                $to = (string) ($body['to'] ?? '');
                if (isset($this->waErrors[$to])) {
                    return Http::response(['error' => ['message' => 'Refused', 'code' => $this->waErrors[$to]]], 400);
                }
                $this->out[] = ['whatsapp', $to, $body];

                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.C'.count($this->out)]]]);
            }
            if (str_contains($url, '/messages')) {
                $this->out[] = ['messenger', (string) ($body['recipient']['id'] ?? ''), $body];

                return Http::response(['recipient_id' => '1', 'message_id' => 'm_'.count($this->out)]);
            }

            return Http::response(['success' => true]);
        });
        $this->inTenant(function () {
            $this->sms = ChannelConnection::create(['type' => 'sms', 'name' => 'Shop SMS', 'external_id' => '+15550001111', 'status' => 'connected',
                'credentials' => ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'secret', 'number_sid' => 'PN1']]);
            $this->telegram = ChannelConnection::create(['type' => 'telegram', 'name' => 'Shop bot', 'external_id' => '111', 'status' => 'connected',
                'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345']]);
            $this->messenger = ChannelConnection::create(['type' => 'messenger', 'name' => 'Shop page', 'external_id' => '555', 'status' => 'connected',
                'credentials' => ['page_id' => '555', 'access_token' => 'tok']]);
        });
    }

    private function inTenant(callable $fn): mixed
    {
        return Tenant::run($this->business->id, $fn);
    }

    private function contact(string $name, ?string $waId = null, array $attrs = []): Contact
    {
        return $this->inTenant(fn () => Contact::create(array_merge(['name' => $name, 'wa_id' => $waId, 'allow_campaign' => true], $attrs)));
    }

    /** The contact wrote to the connection ($windowOpen: within the last 24 hours, for Messenger and Instagram). */
    private function on(ChannelConnection $c, Contact $contact, ?bool $windowOpen = null): void
    {
        $this->inTenant(function () use ($c, $contact, $windowOpen) {
            ChannelIdentity::create(['channel_connection_id' => $c->id, 'contact_id' => $contact->id, 'external_id' => 'ext-'.$contact->name, 'last_seen_at' => now()->subDay()]);
            if ($windowOpen !== null) {
                Conversation::create(['contact_id' => $contact->id, 'channel' => $c->type, 'status' => 'open', 'last_inbound_at' => now()->subHours($windowOpen ? 1 : 30),
                    'window_expires_at' => $windowOpen ? now()->addHours(23) : now()->subHours(6)]);
            }
        });
    }

    private function template(): MessageTemplate
    {
        return $this->inTenant(fn () => MessageTemplate::create(['name' => 'promo', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Sale starts today']]]));
    }

    private function launch(array $body): string
    {
        $id = $this->api()->postJson('/api/v1/campaigns', $body + ['name' => 'Launch', 'audience_type' => 'all_contacts', 'schedule_type' => 'now'])
            ->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/campaigns/{$id}/send-now")->assertOk();

        return $id;
    }

    private function row(string $campaignId, Contact $contact): CampaignContact
    {
        return CampaignContact::withoutGlobalScopes()->where('campaign_id', $campaignId)->where('contact_id', $contact->id)->firstOrFail();
    }

    private function sentOn(string $service): array
    {
        return array_values(array_filter($this->out, fn ($o) => $o[0] === $service));
    }

    public function test_lists_the_channels_a_campaign_can_send_on(): void
    {
        $this->inTenant(fn () => $this->messenger->update(['is_enabled' => false]));
        $rows = collect($this->api()->getJson('/api/v1/campaigns/channels')->assertOk()->json('data'))->keyBy('key');

        $this->assertEqualsCanonicalizing(['whatsapp', $this->sms->id, $this->telegram->id, $this->messenger->id], $rows->keys()->all());
        $this->assertTrue($rows['whatsapp']['supports_templates']);
        $this->assertSame('any_number', $rows[$this->sms->id]['reach']);
        $this->assertSame('existing_contacts', $rows[$this->telegram->id]['reach']);
        $this->assertSame('always', $rows[$this->messenger->id]['window']);
        $this->assertFalse($rows[$this->messenger->id]['can_send']);
        $this->assertSame('switched_off', $rows[$this->messenger->id]['reason']);
        $this->assertSame(10, $rows[$this->sms->id]['rate_per_second']);
    }

    public function test_the_wizard_counts_who_each_channel_reaches(): void
    {
        $both = $this->contact('Both', '919800000001');
        $this->on($this->telegram, $both);
        $botOnly = $this->contact('BotOnly');
        $this->on($this->telegram, $botOnly);
        $this->contact('PhoneOnly', '919800000003');
        $out = $this->contact('Out', '919800000004', ['allow_campaign' => false]);
        $this->on($this->telegram, $out);
        $open = $this->contact('Open');
        $this->on($this->messenger, $open, true);
        $closed = $this->contact('Closed');
        $this->on($this->messenger, $closed, false);

        // A WhatsApp-only request gets exactly the counts it always did.
        $plain = $this->api()->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'all_contacts'])->assertOk()->json('data');
        $this->assertArrayNotHasKey('channels', $plain);
        $this->assertSame(2, $plain['eligible_count']);

        $data = $this->api()->postJson('/api/v1/campaigns/audience/counts', [
            'audience_type' => 'all_contacts', 'channel_connection_id' => $this->telegram->id, 'fallback_channels' => [$this->messenger->id, $this->sms->id],
        ])->assertOk()->json('data');
        $rows = collect($data['channels'])->keyBy('key');
        $this->assertSame(2, $rows[$this->telegram->id]['reachable_count'], 'the opted-out contact is not counted');
        $this->assertSame(1, $rows[$this->messenger->id]['reachable_count'], 'Messenger only within 24 hours');
        $this->assertSame(2, $rows[$this->sms->id]['reachable_count']);
        $this->assertSame(1, $rows[$this->sms->id]['new_count'], 'Both is already reached on Telegram');
        $this->assertSame(4, $data['reachable_count']);
        $this->assertSame(5, $data['consented_count']);
    }

    public function test_a_telegram_campaign_reaches_only_people_who_started_the_bot(): void
    {
        $tara = $this->contact('Tara Rao');
        $this->on($this->telegram, $tara);
        $this->contact('Stranger', '919800000009');

        $id = $this->launch(['channel_connection_id' => $this->telegram->id, 'message_body' => '{Hi|Hello} {{contact.first_name}}, new stock is in.']);

        $sent = $this->sentOn('telegram');
        $this->assertCount(1, $sent);
        $this->assertSame('ext-Tara Rao', $sent[0][1]);
        $this->assertMatchesRegularExpression('/^(Hi|Hello) Tara, new stock is in\.$/', $sent[0][2]['text']);
        $this->assertSame([], $this->sentOn('whatsapp'));
        $this->inTenant(function () use ($id, $tara) {
            $c = Campaign::findOrFail($id);
            $this->assertSame('telegram', $c->channel);
            $this->assertSame(Campaign::REACH_SESSION_MESSAGE, $c->reach_method);
            $this->assertSame(1, $c->total_recipients, 'the stranger is not a recipient');
            $this->assertSame(Campaign::STATUS_SENT, $c->status);
            $row = $this->row($id, $tara);
            $this->assertSame('sent', $row->status);
            $this->assertSame($this->telegram->id, $row->channel);
        });
        $this->api()->getJson("/api/v1/campaigns/{$id}")->assertOk()
            ->assertJsonPath('data.channels.0.key', $this->telegram->id)
            ->assertJsonPath('data.channel_stats.channels.0.sent', 1);
    }

    public function test_the_cascade_tries_each_channel_in_order_and_records_why(): void
    {
        $open = $this->contact('Open', '14155550101');
        $this->on($this->messenger, $open, true);
        $closed = $this->contact('Closed');
        $this->on($this->messenger, $closed, false);
        $this->on($this->telegram, $closed);
        $phone = $this->contact('Phone', '14155550103');
        $stuck = $this->contact('Stuck');
        $this->on($this->messenger, $stuck, false);

        $id = $this->launch(['channel_connection_id' => $this->messenger->id, 'fallback_channels' => [$this->telegram->id, $this->sms->id], 'message_body' => 'Hello {{contact.name}}']);

        $this->assertSame(['ext-Open'], array_column($this->sentOn('messenger'), 1));
        $this->assertSame(['ext-Closed'], array_column($this->sentOn('telegram'), 1));
        $this->assertSame(['+14155550103'], array_column($this->sentOn('sms'), 1));
        $this->assertSame('Hello Phone', $this->sentOn('sms')[0][2]['Body']);

        $this->inTenant(function () use ($id, $open, $closed, $phone, $stuck) {
            $this->assertSame($this->messenger->id, $this->row($id, $open)->channel);
            $this->assertSame([], array_slice($this->row($id, $open)->attempts, 1));

            $row = $this->row($id, $closed);
            $this->assertSame([$this->messenger->id, $this->telegram->id], array_column($row->attempts, 'channel'));
            $this->assertSame(['skipped', 'sent'], array_column($row->attempts, 'outcome'));
            $this->assertSame('window_closed', $row->attempts[0]['reason']);

            $row = $this->row($id, $phone);
            $this->assertSame('sms', $row->channel_type);
            $this->assertSame(['not_on_channel', 'not_on_channel'], array_column(array_slice($row->attempts, 0, 2), 'reason'));
            $this->assertTrue(ChannelIdentity::where('channel_connection_id', $this->sms->id)->where('contact_id', $phone->id)->exists());

            $row = $this->row($id, $stuck);
            $this->assertSame('skipped', $row->status);
            $this->assertSame('window_closed', $row->skip_reason);
            $this->assertSame(['window_closed', 'not_on_channel', 'no_number'], array_column($row->attempts, 'reason'));
            $this->assertNull(Conversation::where('contact_id', $stuck->id)->where('channel', 'telegram')->first(), 'no empty chat for a skipped person');
        });

        $stats = collect($this->api()->getJson("/api/v1/campaigns/{$id}")->assertOk()->json('data.channel_stats.channels'))->keyBy('key');
        $this->assertSame(1, $stats[$this->messenger->id]['sent']);
        $this->assertSame(1, $stats[$this->messenger->id]['skipped']);
        $this->assertSame(1, $stats[$this->telegram->id]['sent']);
        $this->assertSame(1, $stats[$this->sms->id]['sent']);
        $this->assertSame(2, $this->api()->getJson("/api/v1/campaigns/{$id}")->json('data.channel_stats.via_fallback'));

        $recipients = collect($this->api()->getJson("/api/v1/campaigns/{$id}/recipients?group=sent")->assertOk()->json('data.recipients'))->keyBy('contact_id');
        $this->assertSame('telegram', $recipients[$closed->id]['channel_type']);
        $this->assertCount(2, $recipients[$closed->id]['attempts']);
    }

    public function test_a_switched_off_channel_is_passed_over(): void
    {
        $c = $this->contact('Tara', '14155550111');
        $this->on($this->telegram, $c);
        $this->inTenant(fn () => $this->telegram->update(['is_enabled' => false]));

        $id = $this->launch(['channel_connection_id' => $this->telegram->id, 'fallback_channels' => [$this->sms->id], 'message_body' => 'Hi']);

        $this->assertSame([], $this->sentOn('telegram'));
        $this->assertCount(1, $this->sentOn('sms'));
        $this->inTenant(fn () => $this->assertSame('switched_off', $this->row($id, $c)->attempts[0]['reason']));

        // With nothing left that can send, the campaign can't start.
        $this->inTenant(fn () => $this->sms->update(['is_enabled' => false]));
        $draft = $this->api()->postJson('/api/v1/campaigns', ['name' => 'Off', 'audience_type' => 'all_contacts', 'channel_connection_id' => $this->telegram->id,
            'fallback_channels' => [$this->sms->id], 'message_body' => 'Hi'])->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/campaigns/{$draft}/send-now")->assertStatus(400);
    }

    public function test_opted_out_and_blocked_contacts_get_nothing_on_any_channel(): void
    {
        $out = $this->contact('Out', '14155550121', ['allow_campaign' => false]);
        $this->on($this->telegram, $out);
        $blocked = $this->contact('Blocked', '14155550122', ['is_blocked' => true]);
        $this->on($this->telegram, $blocked);
        $ok = $this->contact('Ok', '14155550123');
        $this->on($this->telegram, $ok);

        $id = $this->launch(['channel_connection_id' => $this->telegram->id, 'fallback_channels' => [$this->sms->id, 'whatsapp'], 'message_body' => 'Hi']);
        $this->assertSame(['ext-Ok'], array_column($this->sentOn('telegram'), 1));
        $this->assertSame([], $this->sentOn('sms'));
        $this->assertSame([], $this->sentOn('whatsapp'));

        // Opting out after the campaign was set up is honoured when it sends.
        $this->inTenant(fn () => $ok->update(['allow_campaign' => false]));
        $this->inTenant(fn () => CampaignContact::where('campaign_id', $id)->update(['status' => 'failed', 'error_code' => 'X']));
        $this->api()->postJson("/api/v1/campaigns/{$id}/recipients/{$ok->id}/resend")->assertOk();
        $this->inTenant(fn () => $this->assertSame('opted_out', $this->row($id, $ok)->skip_reason));
        $this->assertCount(1, $this->sentOn('telegram'));
    }

    public function test_whatsapp_refusals_fall_back_but_throttling_does_not(): void
    {
        $template = $this->template();
        $refused = $this->contact('Refused', '14155550131');
        $busy = $this->contact('Busy', '14155550132');
        $this->waErrors = ['14155550131' => 131026, '14155550132' => 130429];

        $id = $this->launch(['reach_method' => 'template', 'message_template_id' => $template->id, 'fallback_channels' => [$this->sms->id]]);

        $sms = $this->sentOn('sms');
        $this->assertSame(['+14155550131'], array_column($sms, 1));
        $this->assertSame('Sale starts today', $sms[0][2]['Body'], 'without a written text the template text goes out');
        $this->inTenant(function () use ($id, $refused, $busy) {
            $row = $this->row($id, $refused);
            $this->assertSame('sent', $row->status);
            $this->assertSame(['whatsapp', $this->sms->id], array_column($row->attempts, 'channel'));
            $this->assertSame('131026', $row->attempts[0]['error_code']);

            $row = $this->row($id, $busy);
            $this->assertSame('failed', $row->status);
            $this->assertSame('130429', $row->error_code);
            $this->assertCount(1, $row->attempts, 'a temporary failure waits for a retry instead');
        });
    }

    public function test_a_late_whatsapp_failure_or_no_delivery_moves_on_to_the_next_channel(): void
    {
        $template = $this->template();
        $failsLater = $this->contact('Later', '14155550141');
        $slow = $this->contact('Slow', '14155550142');
        $quick = $this->contact('Quick', '14155550143');

        $id = $this->launch(['reach_method' => 'template', 'message_template_id' => $template->id, 'fallback_channels' => [$this->sms->id],
            'message_body' => 'Sale today, {{contact.name}}', 'fallback_after_minutes' => 30]);
        $this->assertCount(3, $this->sentOn('whatsapp'));
        $this->assertSame([], $this->sentOn('sms'));

        $wamid = fn (Contact $c) => $this->inTenant(fn () => $this->row($id, $c)->meta_message_id);
        $this->webhook($this->statusPayload($wamid($failsLater), 'failed', '14155550141'))->assertOk();
        $this->webhook($this->statusPayload($wamid($quick), 'delivered', '14155550143'))->assertOk();

        $this->artisan('campaigns:continue-fallbacks')->assertSuccessful();
        $this->assertSame(['+14155550141'], array_column($this->sentOn('sms'), 1));
        $this->assertSame('Sale today, Later', $this->sentOn('sms')[0][2]['Body']);

        $this->travel(31)->minutes();
        $this->artisan('campaigns:continue-fallbacks')->assertSuccessful();
        $this->assertSame(['+14155550141', '+14155550142'], array_column($this->sentOn('sms'), 1));
        $this->artisan('campaigns:continue-fallbacks')->assertSuccessful();
        $this->assertCount(2, $this->sentOn('sms'), 'nobody is moved twice');

        $this->inTenant(function () use ($id, $failsLater, $slow, $quick) {
            $row = $this->row($id, $failsLater);
            $this->assertSame('sms', $row->channel_type);
            $this->assertSame(['sent', 'not_delivered', 'sent'], array_column($row->attempts, 'outcome'));
            $this->assertSame('delivery_failed', $row->attempts[1]['reason']);
            $this->assertSame('not_delivered_in_time', $this->row($id, $slow)->attempts[1]['reason']);
            $this->assertSame('whatsapp', $this->row($id, $quick)->channel_type);
            $this->assertNull($this->row($id, $quick)->fallback_due_at);
            $this->assertSame(3, Campaign::findOrFail($id)->sent_count);
        });
    }

    public function test_whatsapp_only_campaigns_work_as_before(): void
    {
        $template = $this->template();
        $c = $this->contact('Asha', '919800000051');
        $this->contact('NoNumber');

        $id = $this->launch(['channel' => 'whatsapp', 'reach_method' => 'template', 'message_template_id' => $template->id, 'sms_fallback_enabled' => false]);
        $this->assertCount(1, $this->sentOn('whatsapp'));
        $this->inTenant(function () use ($id, $c) {
            $campaign = Campaign::findOrFail($id);
            $this->assertFalse($campaign->isMultiChannel());
            $this->assertSame(1, $campaign->total_recipients);
            $row = $this->row($id, $c);
            $this->assertSame('sent', $row->status);
            $this->assertNull($row->channel, 'the WhatsApp-only path is untouched');
            $this->assertNull($row->attempts);
            $this->assertNull($row->fallback_due_at);
        });
        $this->api()->getJson("/api/v1/campaigns/{$id}")->assertOk()->assertJsonPath('data.channels.0.key', 'whatsapp')->assertJsonCount(1, 'data.channels');
    }

    public function test_the_old_sms_fallback_switch_adds_the_sms_number(): void
    {
        $template = $this->template();
        $body = ['name' => 'Old', 'audience_type' => 'all_contacts', 'reach_method' => 'template', 'message_template_id' => $template->id, 'sms_fallback_enabled' => true];
        $this->api()->postJson('/api/v1/campaigns', $body)->assertCreated()->assertJsonPath('data.fallback_channels', [$this->sms->id]);

        $this->inTenant(fn () => $this->sms->delete());
        $this->api()->postJson('/api/v1/campaigns', $body)->assertCreated()->assertJsonPath('data.fallback_channels', null)
            ->assertJsonPath('data.sms_fallback_enabled', true);
    }

    public function test_bad_channel_choices_are_refused(): void
    {
        $base = ['name' => 'X', 'audience_type' => 'all_contacts'];
        $this->api()->postJson('/api/v1/campaigns', $base + ['channel_connection_id' => $this->telegram->id])
            ->assertStatus(422)->assertJsonValidationErrors('message_body');
        $this->api()->postJson('/api/v1/campaigns', $base + ['campaign_type' => 'drip', 'drip_id' => null, 'fallback_channels' => [$this->sms->id]])
            ->assertStatus(422);
        $this->api()->postJson('/api/v1/campaigns', $base + ['fallback_channels' => ['email-list']])
            ->assertStatus(422)->assertJsonValidationErrors('fallback_channels.0');

        // A channel type with a single connection picks it.
        $this->api()->postJson('/api/v1/campaigns', $base + ['channel' => 'sms', 'message_body' => 'Hi'])->assertCreated()
            ->assertJsonPath('data.channel_connection_id', $this->sms->id)->assertJsonPath('data.channel', 'sms');
    }

    public function test_another_workspace_cannot_use_these_channels(): void
    {
        $user = User::create(['name' => 'Other', 'email' => uniqid('o').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $other = Business::create(['name' => 'Other', 'owner_user_id' => $user->id, 'timezone' => 'UTC']);
        BusinessUser::create(['business_id' => $other->id, 'user_id' => $user->id, 'roles' => ['owner'], 'accepted_at' => now()]);
        $user->update(['current_business_id' => $other->id]);
        $t = $user->createToken('t');
        $t->accessToken->forceFill(['business_id' => $other->id])->save();
        $as = $this->withHeaders(['Authorization' => 'Bearer '.$t->plainTextToken, 'Accept' => 'application/json']);
        $this->app['auth']->forgetGuards();

        $as->postJson('/api/v1/campaigns', ['name' => 'X', 'audience_type' => 'all_contacts', 'channel_connection_id' => $this->telegram->id, 'message_body' => 'Hi'])
            ->assertStatus(422)->assertJsonValidationErrors('channel_connection_id');
        $as->postJson('/api/v1/campaigns', ['name' => 'X', 'audience_type' => 'all_contacts', 'fallback_channels' => [$this->sms->id]])
            ->assertStatus(422)->assertJsonValidationErrors('fallback_channels.0');
        $keys = collect($as->getJson('/api/v1/campaigns/channels')->assertOk()->json('data'))->pluck('key')->all();
        $this->assertSame(['whatsapp'], $keys);
    }
}
