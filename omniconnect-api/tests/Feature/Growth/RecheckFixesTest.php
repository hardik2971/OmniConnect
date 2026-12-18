<?php

namespace Tests\Feature\Growth;

use App\Events\Domain\InboundMessageReceived;
use App\Exceptions\WhatsAppException;
use App\Models\AiChatbot;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Campaigns\CampaignChannels;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\WhatsApp\WebhookProcessor;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Tenant;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** Fixes from the recheck: call minutes and their plan limit, Copilot plan checks, quick replies per channel, WhatsApp on/off. */
class RecheckFixesTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        $this->seed(SubscriptionPlanSeeder::class);
    }

    /** Puts the business on the seeded Pro plan with overridden limits/features. */
    private function subscribe(array $limits = [], array $features = []): void
    {
        $plan = SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $plan->entitlements;
        $ent['limits'] = array_merge($ent['limits'], $limits);
        $ent['features'] = array_merge($ent['features'], $features);
        $plan->update(['entitlements' => $ent]);
        if (! Subscription::system()->where('business_id', $this->business->id)->exists()) {
            $this->inTenant(fn () => Subscription::create(['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay']));
        }
    }

    private function as(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return $this->authHeaders($token);
    }

    private function member(array $roles): string
    {
        $user = User::create(['name' => 'Agent '.uniqid(), 'email' => uniqid('a').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now(), 'is_active' => true]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $t->plainTextToken;
    }

    // ── 1. Call minutes ────────────────────────────────────────────────────────

    public function test_call_minutes_show_the_plan_limit_and_minutes_left_counted_like_the_plan_check(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->subscribe(['voice_minutes_per_month' => 10]);
        $this->inTenant(function () {
            $line = PhoneLine::create(['number' => '+14155550123', 'name' => 'Main', 'status' => 'connected']);
            // 61 s → 2 minutes, 59 s → 1 minute (each call rounded up, like Twilio bills): 3 minutes, not ceil(120 / 60) = 2.
            PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'inbound', 'from_number' => '+14155550111', 'to_number' => $line->number, 'status' => 'completed', 'duration_seconds' => 61]);
            PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'outbound', 'from_number' => $line->number, 'to_number' => '+14155550222', 'status' => 'completed', 'duration_seconds' => 59]);
            PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'outbound', 'from_number' => $line->number, 'to_number' => '+14155550333', 'status' => 'no_answer']);
            $old = PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'inbound', 'from_number' => '+14155550444', 'to_number' => $line->number, 'status' => 'completed', 'duration_seconds' => 600]);
            $old->forceFill(['created_at' => now()->subMonthNoOverflow()->startOfMonth()])->save();
        });
        // Another workspace's calls are not counted.
        $other = Business::create(['name' => 'Other', 'owner_user_id' => $this->user->id]);
        Tenant::run($other->id, fn () => PhoneCall::create(['direction' => 'inbound', 'from_number' => '+1', 'to_number' => '+2', 'status' => 'completed', 'duration_seconds' => 300]));

        $this->getJson('/api/v1/phone/usage', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.minutes', 3)
            ->assertJsonPath('data.inbound_minutes', 2)
            ->assertJsonPath('data.outbound_minutes', 1)
            ->assertJsonPath('data.calls', 2)
            ->assertJsonPath('data.limit', 10)
            ->assertJsonPath('data.remaining', 7)
            ->assertJsonPath('data.lines.0.minutes', 3);
        $this->assertSame(3, app(EntitlementService::class)->usedFor($this->business->id, 'voice_minutes_per_month'));
        $this->assertSame(3, app(EntitlementService::class)->usage($this->business->id)['voice_minutes']['used']);

        // Unlimited plan: no limit, nothing "left".
        $this->subscribe(['voice_minutes_per_month' => null]);
        $this->getJson('/api/v1/phone/usage', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.limit', null)->assertJsonPath('data.remaining', null);
    }

    // ── 2. Copilot ─────────────────────────────────────────────────────────────

    private function suggest(array $actions): array
    {
        config(['services.anthropic.key' => 'test', 'services.ai.provider' => 'anthropic']);
        self::$claudeReply = json_encode(['reply' => 'Here.', 'pages' => [], 'chatbot' => null, 'actions' => $actions]);

        return $this->postJson('/api/v1/copilot/messages', ['message' => 'Do it'], $this->as($this->token))->assertOk()->json('data.messages.1');
    }

    public function test_confirming_a_copilot_suggestion_needs_a_live_plan(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $id = $this->suggest([['type' => 'create_quick_reply', 'title' => 'Thanks', 'body' => 'Thank you!']])['actions'][0]['id'];

        $this->business->update(['trial_ends_at' => now()->subDay()]); // the trial ran out meanwhile
        $this->postJson("/api/v1/copilot/actions/{$id}/confirm", [], $this->as($this->token))
            ->assertStatus(402)->assertJsonPath('data.code', 'SUBSCRIPTION_REQUIRED');
        $this->assertSame(0, $this->inTenant(fn () => CannedResponse::count()));
    }

    public function test_copilot_switches_need_the_plan_feature_to_switch_on(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->subscribe();
        $agent = $this->inTenant(fn () => AiChatbot::create(['name' => 'Sales agent', 'is_active' => false]));
        $id = $this->suggest([['type' => 'switch_ai_agent', 'ai_agent_id' => $agent->id, 'on' => true]])['actions'][0]['id'];

        // The plan loses AI agents before the person confirms: nothing is switched on.
        $this->subscribe([], ['ai_agent' => false]);
        $this->postJson("/api/v1/copilot/actions/{$id}/confirm", [], $this->as($this->token))->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', fn ($e) => str_contains($e, 'upgrade'));
        $this->assertFalse($this->inTenant(fn () => $agent->fresh()->is_active));

        // Not even suggested while the plan lacks it; switching off stays possible.
        $message = $this->suggest([['type' => 'switch_ai_agent', 'ai_agent_id' => $agent->id, 'on' => true]]);
        $this->assertCount(0, $message['actions']);
        $this->assertStringContainsString('Not suggested', $message['content']);

        $this->inTenant(fn () => $agent->update(['is_active' => true]));
        $off = $this->suggest([['type' => 'switch_ai_agent', 'ai_agent_id' => $agent->id, 'on' => false]])['actions'][0]['id'];
        $this->postJson("/api/v1/copilot/actions/{$off}/confirm", [], $this->as($this->token))->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    // ── 3. Quick replies per channel ───────────────────────────────────────────

    public function test_quick_replies_can_be_kept_to_channels_and_the_picker_lists_those_of_the_chat(): void
    {
        $this->createTenant();
        $h = $this->authHeaders();
        $all = $this->postJson('/api/v1/canned-responses', ['title' => 'Everywhere', 'body' => 'Hi'], $h)->assertCreated()->assertJsonPath('data.channels', null)->json('data.id');
        $this->postJson('/api/v1/canned-responses', ['title' => 'Empty list', 'body' => 'Hi', 'channels' => []], $h)->assertCreated()->assertJsonPath('data.channels', null);
        $tg = $this->postJson('/api/v1/canned-responses', ['title' => 'Telegram', 'body' => 'Hi', 'channels' => ['telegram', 'sms']], $h)
            ->assertCreated()->assertJsonPath('data.channels', ['telegram', 'sms'])->json('data.id');
        $this->postJson('/api/v1/canned-responses', ['title' => 'Bad', 'body' => 'Hi', 'channels' => ['fax']], $h)->assertUnprocessable()->assertJsonValidationErrors('channels.0');

        $titles = fn (string $channel) => collect($this->getJson('/api/v1/canned-responses?per_page=100&channel='.$channel, $h)->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
        $this->assertSame(['Empty list', 'Everywhere', 'Telegram'], $titles('telegram'));
        $this->assertSame(['Empty list', 'Everywhere'], $titles('whatsapp'));
        $this->assertCount(3, $this->getJson('/api/v1/canned-responses?per_page=100', $h)->json('data'));

        // Back to every channel; and a reply kept to Telegram does not answer by itself on WhatsApp.
        $this->patchJson("/api/v1/canned-responses/{$tg}", ['channels' => null], $h)->assertOk()->assertJsonPath('data.channels', null);
        $this->inTenant(function () use ($all) {
            $r = CannedResponse::find($all);
            $r->channels = ['telegram'];
            $this->assertTrue($r->appliesTo('telegram'));
            $this->assertFalse($r->appliesTo('whatsapp'));
            $this->assertFalse($r->appliesTo(null)); // older chats without a channel are WhatsApp
        });
    }

    // ── 4. The main WhatsApp number on/off ─────────────────────────────────────

    public function test_only_administrators_switch_the_whatsapp_number_and_it_is_on_by_default(): void
    {
        $this->createTenant();
        $this->getJson('/api/v1/channels', $this->authHeaders())->assertOk()->assertJsonPath('data.whatsapp.is_enabled', true);

        $operator = $this->member(['operator']);
        $this->patchJson('/api/v1/channels/whatsapp', ['is_enabled' => false], $this->as($operator))->assertForbidden();
        $this->assertTrue($this->business->fresh()->isWhatsappEnabled());

        $this->patchJson('/api/v1/channels/whatsapp', ['is_enabled' => false], $this->as($this->token))->assertOk()
            ->assertJsonPath('data.is_enabled', false)->assertJsonPath('data.connected', true);
        $this->getJson('/api/v1/channels', $this->as($this->token))->assertJsonPath('data.whatsapp.is_enabled', false);
        $this->assertFalse($this->business->fresh()->isWhatsappEnabled());
        $this->patchJson('/api/v1/channels/whatsapp', [], $this->as($this->token))->assertUnprocessable();
    }

    public function test_a_switched_off_whatsapp_number_sends_nothing_and_does_not_automate(): void
    {
        $this->createTenant();
        $this->business->update(['whatsapp_enabled' => false]);
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.x']]])]);
        $this->app->forgetInstance(WhatsAppCloudService::class);
        $this->app->forgetInstance(OutboundMessageService::class);
        $this->app->forgetInstance(ConversationService::class);

        // Inbox: the reply fails with the reason, nothing reaches Meta.
        $contact = $this->makeContact('919800000001');
        $chat = $this->inTenant(fn () => Conversation::create(['contact_id' => $contact->id, 'channel' => 'whatsapp', 'status' => 'open',
            'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
        $sent = $this->inTenant(fn () => app(OutboundMessageService::class)->sendText($chat, 'Hello', $this->user));
        $this->assertSame('failed', $sent->status);
        $this->assertSame(OutboundMessageService::ERR_SWITCHED_OFF, $sent->error_code);
        $this->assertStringContainsString('switched off', $sent->error_message);

        // Any other WhatsApp send (chatbots, payments, groups…) is refused by the client itself.
        try {
            app(WhatsAppCloudService::class)->sendText($this->business->fresh(), '919800000001', 'Hi');
            $this->fail('A switched-off number must not send.');
        } catch (WhatsAppException $e) {
            $this->assertSame(409, $e->getCode() ?: 409);
        }
        Http::assertNothingSent();

        // Campaigns: WhatsApp can't send and says why.
        $whatsapp = $this->inTenant(fn () => collect(app(CampaignChannels::class)->options())->firstWhere('key', 'whatsapp'));
        $this->assertFalse($whatsapp['can_send']);
        $this->assertSame(CampaignChannels::SWITCHED_OFF, $whatsapp['reason']);

        // Inbound: the message is stored, but no automation runs.
        Event::fake([InboundMessageReceived::class]);
        $this->inTenant(fn () => app(WebhookProcessor::class)->handleInbound($this->business->fresh(), ['id' => 'wamid.in.1', 'from' => '919800000002', 'type' => 'text', 'text' => ['body' => 'Hi'], 'timestamp' => (string) now()->timestamp], 'Asha'));
        $this->assertTrue($this->inTenant(fn () => Message::where('wamid', 'wamid.in.1')->exists()));
        Event::assertDispatched(InboundMessageReceived::class, fn ($e) => $e->automate === false);

        // Switched on again: sends as before.
        $this->business->update(['whatsapp_enabled' => true]);
        $again = $this->inTenant(fn () => app(OutboundMessageService::class)->sendText($chat->fresh(), 'Hello again', $this->user));
        $this->assertSame('sent', $again->status);
        $this->assertTrue($this->inTenant(fn () => collect(app(CampaignChannels::class)->options())->firstWhere('key', 'whatsapp')['can_send']));
    }

    public function test_whatsapp_stays_on_and_automates_for_existing_workspaces(): void
    {
        $this->createTenant();
        $this->app->forgetInstance(ConversationService::class);
        $this->assertTrue($this->business->fresh()->isWhatsappEnabled());
        Event::fake([InboundMessageReceived::class]);
        $this->inTenant(fn () => app(WebhookProcessor::class)->handleInbound($this->business->fresh(), ['id' => 'wamid.in.2', 'from' => '919800000003', 'type' => 'text', 'text' => ['body' => 'Hi'], 'timestamp' => (string) now()->timestamp], 'Ben'));
        Event::assertDispatched(InboundMessageReceived::class, fn ($e) => $e->automate === true);
        $this->assertSame(1, $this->inTenant(fn () => Contact::where('wa_id', '919800000003')->count()));
    }
}
