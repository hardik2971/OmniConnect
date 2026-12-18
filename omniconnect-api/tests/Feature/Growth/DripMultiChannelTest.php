<?php

namespace Tests\Feature\Growth;

use App\Models\Campaign;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\DripRecipient;
use App\Models\DripRecipientMessage;
use App\Models\MessageTemplate;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Core\CoreTestCase;

/** Drip campaigns on the campaign's channels and fallbacks (the path one-off campaigns use), WhatsApp-only drips unchanged. */
class DripMultiChannelTest extends CoreTestCase
{
    private ChannelConnection $telegram;

    /** @var array<int, array{0: string, 1: string, 2: array}> [service, to, body] */
    private array $out = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $body = json_decode($r->body(), true) ?: [];
            if (str_contains($r->url(), 'api.telegram.org')) {
                $this->out[] = ['telegram', (string) ($body['chat_id'] ?? ''), $body];

                return Http::response(['ok' => true, 'result' => ['message_id' => count($this->out)]]);
            }
            if (str_contains($r->url(), '111222333/messages')) {
                $this->out[] = ['whatsapp', (string) ($body['to'] ?? ''), $body];

                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.D'.count($this->out)]]]);
            }

            return Http::response(['success' => true]);
        });
        $this->telegram = $this->inTenant(fn () => ChannelConnection::create(['type' => 'telegram', 'name' => 'Shop bot', 'external_id' => '111', 'status' => 'connected',
            'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345']]));
    }

    private function inTenant(callable $fn): mixed
    {
        return Tenant::run($this->business->id, $fn);
    }

    private function contact(string $name, ?string $waId, bool $onTelegram): Contact
    {
        return $this->inTenant(function () use ($name, $waId, $onTelegram) {
            $c = Contact::create(['name' => $name, 'wa_id' => $waId, 'allow_campaign' => true]);
            if ($onTelegram) {
                ChannelIdentity::create(['channel_connection_id' => $this->telegram->id, 'contact_id' => $c->id, 'external_id' => 'tg-'.$name, 'last_seen_at' => now()]);
            }

            return $c;
        });
    }

    private function drip(): string
    {
        $t = $this->inTenant(fn () => MessageTemplate::create(['name' => 'welcome', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Welcome to the shop, enjoy 10% off.']]]));

        return $this->api()->postJson('/api/v1/drips', ['name' => 'Onboarding', 'messages' => [
            ['sort_order' => 1, 'message_template_id' => $t->id, 'delay_value' => 0, 'delay_unit' => 'minutes'],
            ['sort_order' => 2, 'message_template_id' => $t->id, 'delay_value' => 2, 'delay_unit' => 'days'],
        ]])->assertCreated()->json('data.id');
    }

    private function launch(array $body): string
    {
        $id = $this->api()->postJson('/api/v1/campaigns', $body + ['name' => 'Drip run', 'campaign_type' => 'drip', 'drip_id' => $this->drip(), 'audience_type' => 'all_contacts'])
            ->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/campaigns/{$id}/send-now")->assertOk();

        return $id;
    }

    /** @return array<string, DripRecipientMessage> first step's delivery per contact name */
    private function firstSteps(string $campaignId): array
    {
        return $this->inTenant(fn () => DripRecipient::with(['contact', 'messages.dripMessage'])->where('campaign_id', $campaignId)->get()
            ->mapWithKeys(fn ($r) => [$r->contact->name => $r->messages->sortBy(fn ($m) => $m->dripMessage->sort_order)->first()])->all());
    }

    private function sentOn(string $service): array
    {
        return array_values(array_filter($this->out, fn ($o) => $o[0] === $service));
    }

    public function test_a_drip_sends_on_its_channel_and_falls_back(): void
    {
        $this->contact('Tara', '919800000001', true);
        $this->contact('Phone', '919800000002', false);
        $this->contact('Nowhere', null, false);

        $id = $this->launch(['channel_connection_id' => $this->telegram->id, 'fallback_channels' => ['whatsapp']]);

        $this->inTenant(fn () => $this->assertTrue(Campaign::findOrFail($id)->isMultiChannel()));
        $tg = $this->sentOn('telegram');
        $this->assertCount(1, $tg);
        $this->assertSame('tg-Tara', $tg[0][1]);
        $this->assertSame('Welcome to the shop, enjoy 10% off.', $tg[0][2]['text'], 'other channels send the step\'s text');
        $wa = $this->sentOn('whatsapp');
        $this->assertCount(1, $wa);
        $this->assertSame('919800000002', $wa[0][1]);
        $this->assertSame('template', $wa[0][2]['type'], 'WhatsApp still sends the step\'s template');
        $this->assertSame('welcome', $wa[0][2]['template']['name']);

        $steps = $this->firstSteps($id);
        $this->assertSame(['Phone', 'Tara'], collect($steps)->keys()->sort()->values()->all(), 'only reachable contacts are enrolled');
        $this->assertSame('sent', $steps['Tara']->status);
        $this->assertSame('telegram', $steps['Tara']->channel_type);
        $this->assertSame('whatsapp', $steps['Phone']->channel_type);
        $this->inTenant(fn () => $this->assertSame(2, DripRecipient::where('campaign_id', $id)->where('status', 'active')->where('current_step_order', 2)->count()));

        $rows = collect($this->api()->getJson("/api/v1/campaigns/{$id}/recipients")->assertOk()->json('data.recipients'))->keyBy('name');
        $this->assertSame('telegram', $rows['Tara']['steps'][0]['channel_type']);
    }

    public function test_a_whatsapp_drip_falls_back_to_another_channel_for_people_without_a_number(): void
    {
        $this->contact('NoNumber', null, true);
        $this->contact('Phone', '919800000002', true);

        $id = $this->launch(['fallback_channels' => [$this->telegram->id]]);

        $this->assertSame(['919800000002'], array_column($this->sentOn('whatsapp'), 1), 'WhatsApp first, as the template');
        $this->assertSame(['tg-NoNumber'], array_column($this->sentOn('telegram'), 1));
        $this->assertSame('telegram', $this->firstSteps($id)['NoNumber']->channel_type);

        // The wizard's counts for a drip on these channels.
        $data = $this->api()->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'all_contacts', 'campaign_type' => 'drip',
            'fallback_channels' => [$this->telegram->id]])->assertOk()->json('data');
        $this->assertSame(2, $data['reachable_count']);
    }

    public function test_a_whatsapp_only_drip_is_unchanged(): void
    {
        $this->contact('Phone', '919800000002', true);
        $this->contact('NoNumber', null, true);

        $id = $this->launch([]);

        $this->inTenant(fn () => $this->assertFalse(Campaign::findOrFail($id)->isMultiChannel()));
        $this->assertSame(['919800000002'], array_column($this->sentOn('whatsapp'), 1));
        $this->assertSame([], $this->sentOn('telegram'));
        $step = $this->firstSteps($id)['Phone'];
        $this->assertSame('sent', $step->status);
        $this->assertNull($step->channel_type);
    }
}
