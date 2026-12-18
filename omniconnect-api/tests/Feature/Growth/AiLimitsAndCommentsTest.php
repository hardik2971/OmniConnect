<?php

namespace Tests\Feature\Growth;

use App\Exceptions\AiSpendLimitException;
use App\Models\AiProviderKey;
use App\Models\AiProviderSetting;
use App\Models\AiUsageLog;
use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\CommentEvent;
use App\Models\CommentRule;
use App\Models\Notification;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AI\ClaudeClient;
use App\Services\Channels\SmsDriver;
use App\Services\Social\Comments\CommentAutomationService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Tenant;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Core\CoreTestCase;

/** Comment to DM (AI use counted, posts typed by hand), spending limits on own AI keys, voicemail notices. */
class AiLimitsAndCommentsTest extends CoreTestCase
{
    /** @var list<array{url: string, method: string}> */
    private array $calls = [];

    private string $aiAnswer = 'YES';

    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        Cache::flush();
        $this->app->forgetInstance(ClaudeClient::class);
        config([
            'app.url' => 'https://api.test',
            'services.ai.provider' => null,
            'services.anthropic.key' => 'sk-platform', 'services.anthropic.model' => 'claude-platform',
            'services.openai.key' => null, 'services.openai.base_url' => null,
        ]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->calls[] = ['url' => $url, 'method' => $r->method()];

            return match (true) {
                str_starts_with($url, 'https://api.anthropic.com/') => Http::response(['model' => 'claude-platform', 'content' => [['type' => 'text', 'text' => $this->aiAnswer]],
                    'usage' => ['input_tokens' => 40, 'output_tokens' => 2]]),
                str_starts_with($url, 'https://api.openai.com/') => Http::response(['model' => 'gpt-4o-mini', 'choices' => [['message' => ['content' => 'Hello']]],
                    'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 30]]),
                str_ends_with($url, '/777_5') => Http::response(['id' => '777_5', 'message' => 'Old launch post', 'full_picture' => 'https://cdn.test/5.jpg',
                    'permalink_url' => 'https://fb.test/5', 'created_time' => '2025-01-01T10:00:00+0000', 'from' => ['id' => '777', 'name' => 'My Shop']]),
                str_ends_with($url, '/777_6') => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400),
                str_ends_with($url, '/ig_7') => Http::response(['id' => 'ig_7', 'caption' => 'Ad reel', 'media_type' => 'VIDEO', 'thumbnail_url' => 'https://cdn.test/t7.jpg',
                    'permalink' => 'https://ig.test/p/7', 'owner' => ['id' => '888']]),
                str_ends_with($url, '/ig_8') => Http::response(['id' => 'ig_8', 'caption' => 'Not ours', 'media_type' => 'IMAGE', 'owner' => ['id' => '555']]),
                str_contains($url, 'twilio.com') => Http::response(['incoming_phone_numbers' => [['sid' => 'PN1', 'friendly_name' => 'Main', 'voice_url' => '', 'capabilities' => ['voice' => true]]], 'sid' => 'X']),
                default => Http::response(['success' => true, 'id' => 'x']),
            };
        });
        $this->createTenant(connected: false);
    }

    private function aiCalls(string $host = 'api.anthropic.com'): int
    {
        return count(array_filter($this->calls, fn ($c) => str_contains($c['url'], $host)));
    }

    private function page(): ChannelConnection
    {
        return Tenant::run($this->business->id, fn () => ChannelConnection::create(['type' => 'messenger', 'external_id' => '777', 'name' => 'My Shop',
            'status' => ChannelConnection::CONNECTED, 'credentials' => ['page_id' => '777', 'access_token' => 'PAGE'], 'details' => ['comments_subscribed' => true]]));
    }

    private function comment(ChannelConnection $c, string $id, string $text): CommentEvent
    {
        Tenant::run($this->business->id, fn () => app(CommentAutomationService::class)->handle($c, [
            'id' => $id, 'post_id' => '777_1', 'parent_id' => null, 'from' => 'u_'.$id, 'name' => 'Asha', 'text' => $text,
        ]));

        return CommentEvent::withoutGlobalScopes()->where('comment_id', $id)->sole();
    }

    private function aiRule(array $over = []): void
    {
        Tenant::run($this->business->id, fn () => CommentRule::create($over + ['name' => 'Price', 'channel' => 'facebook', 'trigger_type' => 'ai_intent',
            'intent' => 'People asking about the price', 'like_comment' => true]));
    }

    private function planWithAiReplies(int $limit): void
    {
        $this->seed(SubscriptionPlanSeeder::class);
        $plan = SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $plan->entitlements;
        $ent['limits']['ai_replies_per_month'] = $limit;
        $plan->update(['entitlements' => $ent]);
        Tenant::run($this->business->id, fn () => Subscription::create(['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay']));
    }

    private function member(array $roles): array
    {
        $user = User::create(['name' => 'Member '.implode(',', $roles), 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $plain = $user->createToken('test');
        $plain->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return [$user, $plain->plainTextToken];
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    // ---- Comment to DM: AI use ------------------------------------------------------------------

    public function test_the_comment_ai_check_is_tagged_and_counts_as_an_ai_reply(): void
    {
        $c = $this->page();
        $this->aiRule();
        $this->assertSame('done', $this->comment($c, 'c1', 'how much is it?')->status);

        $log = AiUsageLog::withoutGlobalScopes()->sole();
        $this->assertSame(['comment_dm', false], [$log->feature, $log->own_key]);
        $this->assertSame(1, app(EntitlementService::class)->usedFor($this->business->id, 'ai_replies_per_month'));
        // The usage report names it.
        $this->api()->getJson('/api/v1/ai-providers/usage')->assertOk()->assertJsonPath('data.by_feature.0.label', 'Comment to DM');
    }

    public function test_at_the_plan_cap_the_ai_is_not_asked_and_keywords_decide(): void
    {
        $this->planWithAiReplies(1);
        $c = $this->page();
        $this->aiRule();
        $this->assertSame('done', $this->comment($c, 'c1', 'how much?')->status);
        $this->assertSame(1, $this->aiCalls());

        // The cap is reached: no AI call, no match, and the activity says why.
        $e = $this->comment($c, 'c2', 'price please');
        $this->assertSame(1, $this->aiCalls());
        $this->assertSame('no_match', $e->status);
        $this->assertStringContainsString('AI replies for this month are used up', $e->note);

        // A rule with keywords falls back to them.
        Tenant::run($this->business->id, fn () => CommentRule::query()->update(['keywords' => ['price']]));
        $this->assertSame('done', $this->comment($c, 'c3', 'what is the price')->status);
        $this->assertSame('no_match', $this->comment($c, 'c4', 'lovely')->status);
        $this->assertSame(1, $this->aiCalls());
    }

    public function test_on_its_own_key_the_plan_cap_does_not_stop_the_ai_check(): void
    {
        $this->planWithAiReplies(0);
        Tenant::run($this->business->id, function () {
            AiProviderKey::create(['provider' => 'openai', 'api_key' => 'sk-own-1234', 'key_last4' => '1234', 'is_enabled' => true, 'default_model' => 'gpt-4o-mini']);
            AiProviderSetting::create(['default_provider' => 'openai']);
        });
        $this->aiRule();
        $this->aiAnswer = 'NO';
        $this->comment($this->page(), 'c1', 'how much?');
        $this->assertSame(1, $this->aiCalls('api.openai.com'));
        $this->assertSame(0, app(EntitlementService::class)->usedFor($this->business->id, 'ai_replies_per_month'));
    }

    // ---- Comment to DM: posts typed by hand ------------------------------------------------------

    public function test_a_post_id_typed_by_hand_is_checked_against_the_account(): void
    {
        $fb = $this->page();
        $ig = Tenant::run($this->business->id, fn () => ChannelConnection::create(['type' => 'instagram', 'external_id' => '888', 'name' => 'myshop',
            'status' => ChannelConnection::CONNECTED, 'credentials' => ['page_id' => '777', 'access_token' => 'PAGE'], 'details' => ['comments_subscribed' => true]]));
        $lookup = fn (string $conn, string $id) => $this->api()->getJson('/api/v1/comment-automations/posts/lookup?'.http_build_query(['channel_connection_id' => $conn, 'post_id' => $id]));

        // A Facebook id without the Page prefix gets it.
        $lookup($fb->id, '5')->assertOk()->assertJsonPath('data.id', '777_5')->assertJsonPath('data.caption', 'Old launch post');
        $lookup($fb->id, '777_6')->assertStatus(422)->assertJsonPath('errors.post_id.0', 'No post with this ID was found on this account.');
        // Another Page's post is refused without asking Meta.
        $before = count($this->calls);
        $lookup($fb->id, '999_5')->assertStatus(422);
        $this->assertCount($before, $this->calls);
        $lookup($fb->id, 'bad id!')->assertStatus(422)->assertJsonValidationErrors('post_id');

        $lookup($ig->id, 'ig_7')->assertOk()->assertJsonPath('data.id', 'ig_7')->assertJsonPath('data.thumbnail_url', 'https://cdn.test/t7.jpg');
        $lookup($ig->id, 'ig_8')->assertStatus(422);

        // Roles and workspaces.
        [, $operator] = $this->member(['operator']);
        $this->as($operator)->getJson('/api/v1/comment-automations/posts/lookup?'.http_build_query(['channel_connection_id' => $fb->id, 'post_id' => '5']))->assertForbidden();
        $mine = $this->token;
        Tenant::set(null);
        $this->createTenant(connected: false);
        $this->as($this->token)->getJson('/api/v1/comment-automations/posts/lookup?'.http_build_query(['channel_connection_id' => $fb->id, 'post_id' => '5']))->assertNotFound();
        $this->assertNotSame($mine, $this->token);
    }

    // ---- AI keys: spending limits ----------------------------------------------------------------

    private function ownOpenAi(): void
    {
        Tenant::run($this->business->id, function () {
            AiProviderKey::create(['provider' => 'openai', 'api_key' => 'sk-own-1234', 'key_last4' => '1234', 'is_enabled' => true, 'default_model' => 'gpt-4o-mini']);
            AiProviderSetting::create(['default_provider' => 'openai']);
        });
    }

    private function chat(): string
    {
        return Tenant::run($this->business->id, fn () => app(ClaudeClient::class)->for('inbox')->complete('Be brief.', [['role' => 'user', 'content' => 'Hi']], 50));
    }

    private function saveLimits(array $body): TestResponse
    {
        return $this->api()->putJson('/api/v1/ai-providers/limits', $body);
    }

    public function test_limits_are_admin_only_and_a_cost_cap_needs_prices(): void
    {
        $this->ownOpenAi();
        $this->api()->getJson('/api/v1/ai-providers/limits')->assertOk()
            ->assertJsonPath('data.limits.warn_percent', 80)->assertJsonPath('data.overall.state', 'ok')->assertJsonPath('data.overall.max_tokens', null);

        $this->saveLimits(['providers' => ['openai' => ['max_cost' => 5]]])->assertStatus(422)->assertJsonValidationErrors('providers.openai.input_price');
        $this->saveLimits(['overall' => ['max_cost' => 5]])->assertStatus(422)->assertJsonValidationErrors('overall.max_cost');
        $this->saveLimits(['providers' => ['nope' => ['max_tokens' => 5]]])->assertStatus(422);
        $this->saveLimits(['warn_percent' => 120])->assertStatus(422);
        $this->saveLimits(['warn_percent' => 75, 'overall' => ['max_cost' => 5], 'providers' => ['openai' => ['max_tokens' => 1000, 'input_price' => 0.15, 'output_price' => 0.6]]])
            ->assertOk()->assertJsonPath('data.limits.warn_percent', 75)->assertJsonPath('data.limits.providers.openai.max_tokens', 1000)
            ->assertJsonPath('data.providers.0.provider', 'openai');

        [, $operator] = $this->member(['operator']);
        $this->as($operator)->getJson('/api/v1/ai-providers/limits')->assertForbidden();
        $this->as($operator)->putJson('/api/v1/ai-providers/limits', ['warn_percent' => 90])->assertForbidden();
    }

    public function test_own_keys_warn_then_stop_at_the_limit_without_calling_the_provider(): void
    {
        $this->ownOpenAi();
        [$admin] = $this->member(['administrator']);
        [$agent] = $this->member(['operator']);
        // Each call uses 80 tokens: 1 call = 50%, 2 = 100%.
        $this->saveLimits(['warn_percent' => 50, 'providers' => ['openai' => ['max_tokens' => 160]]])->assertOk();

        $this->assertSame('Hello', $this->chat());
        $warn = Notification::withoutGlobalScopes()->where('title', 'OpenAI spending at 50%')->pluck('user_id')->sort()->values()->all();
        $this->assertEquals(collect([$this->owner->id, $admin->id])->sort()->values()->all(), $warn);
        $this->assertSame('Hello', $this->chat());
        $this->assertSame(2, Notification::withoutGlobalScopes()->where('title', 'OpenAI spending limit reached')->count());
        $this->assertSame(0, Notification::withoutGlobalScopes()->where('user_id', $agent->id)->count());

        try {
            $this->chat();
            $this->fail('The limit did not stop the call.');
        } catch (AiSpendLimitException $e) {
            $this->assertSame(429, $e->status);
            $this->assertStringContainsString('monthly limit you set for OpenAI has been reached', $e->getMessage());
        }
        $this->assertSame(2, $this->aiCalls('api.openai.com'));
        $this->api()->getJson('/api/v1/ai-providers/limits')->assertOk()
            ->assertJsonPath('data.providers.0.state', 'reached')->assertJsonPath('data.providers.0.percent', 100)->assertJsonPath('data.providers.0.tokens_used', 160);

        // Raising the limit lets calls through again; the platform's AI is never counted.
        $this->saveLimits(['providers' => ['openai' => ['max_tokens' => 1000]]])->assertOk();
        $this->assertSame('Hello', $this->chat());
        $this->assertSame(1, Notification::withoutGlobalScopes()->where('title', 'OpenAI spending at 50%')->where('user_id', $this->owner->id)->count());
    }

    public function test_an_overall_cost_cap_counts_every_own_key_but_not_the_platform(): void
    {
        $this->ownOpenAi();
        // 80 tokens per call: 50 in × $10 + 30 out × $10 per million = $0.0008.
        $this->saveLimits(['overall' => ['max_cost' => 0.01], 'providers' => ['openai' => ['input_price' => 10, 'output_price' => 10]]])->assertOk();
        // Platform calls (a workspace without its key for the feature) are not limited.
        Tenant::run($this->business->id, fn () => AiUsageLog::create(['provider' => 'anthropic', 'model' => 'x', 'feature' => 'inbox', 'own_key' => false, 'input_tokens' => 10_000_000, 'output_tokens' => 0]));
        $this->assertSame('Hello', $this->chat());
        Tenant::run($this->business->id, fn () => AiUsageLog::create(['provider' => 'openai', 'model' => 'x', 'feature' => 'inbox', 'own_key' => true, 'input_tokens' => 1000, 'output_tokens' => 0]));
        $this->expectException(AiSpendLimitException::class);
        $this->expectExceptionMessage('The monthly AI spending limit you set has been reached');
        $this->chat();
    }

    public function test_a_workspace_without_limits_is_unchanged(): void
    {
        $this->ownOpenAi();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('Hello', $this->chat());
        }
        $this->assertNull(AiProviderSetting::withoutGlobalScopes()->sole()->limits);
        $this->assertSame(0, Notification::withoutGlobalScopes()->count());
    }

    // ---- Voicemail ------------------------------------------------------------------------------

    private function voicemailCall(array $forward = []): array
    {
        $id = $this->api()->postJson('/api/v1/phone/lines', ['account_sid' => 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'auth_token' => 'tok', 'number' => '+1 415 555 0123'])
            ->assertCreated()->json('data.id');
        $line = PhoneLine::withoutGlobalScopes()->findOrFail($id);
        $line->forceFill(['settings' => ['forward_user_ids' => $forward]])->save();
        $call = Tenant::run($this->business->id, fn () => PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'inbound', 'from_number' => '+919876543210',
            'to_number' => '+14155550123', 'external_id' => 'CA1', 'status' => 'in_progress']));

        return [$line, $call];
    }

    private function voicemail(PhoneLine $line, PhoneCall $call, string $status = 'completed'): TestResponse
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $path = "calls/{$call->id}/voicemail";
        $fields = ['CallSid' => 'CA1', 'RecordingSid' => 'REvm', 'RecordingStatus' => $status, 'RecordingDuration' => '12'];
        $sig = SmsDriver::signature('tok', "https://api.test/api/v1/webhooks/phone/{$line->id}/$path", $fields);

        return $this->call('POST', "/api/v1/webhooks/phone/{$line->id}/$path", [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => $sig], http_build_query($fields));
    }

    public function test_a_voicemail_tells_the_people_the_line_rings_once(): void
    {
        [$agent] = $this->member(['operator']);
        [$writer] = $this->member(['template_manager']); // can't open calls: left out
        [$admin] = $this->member(['administrator']);
        [$line, $call] = $this->voicemailCall([$agent->id, $writer->id]);

        $this->voicemail($line, $call)->assertOk();
        $this->voicemail($line, $call)->assertOk(); // Twilio reports again
        $n = Notification::withoutGlobalScopes()->where('title', 'New voicemail')->get();
        $this->assertSame([$agent->id], $n->pluck('user_id')->all());
        $this->assertSame('call', $n[0]->type);
        $this->assertSame('/calling/phone?call='.$call->id, $n[0]->link);
        $this->assertSame('+919876543210 left a voicemail on '.$line->name.' (12s).', $n[0]->body);
        $this->assertNotContains($admin->id, $n->pluck('user_id')->all());
    }

    public function test_a_voicemail_on_a_line_without_people_tells_owners_and_administrators(): void
    {
        [$admin] = $this->member(['administrator']);
        [$agent] = $this->member(['operator']);
        [$line, $call] = $this->voicemailCall();

        $this->voicemail($line, $call, 'absent')->assertOk();
        $this->assertSame(0, Notification::withoutGlobalScopes()->count());
        $this->voicemail($line, $call)->assertOk();
        $ids = Notification::withoutGlobalScopes()->where('title', 'New voicemail')->pluck('user_id')->sort()->values()->all();
        $this->assertEquals(collect([$this->owner->id, $admin->id])->sort()->values()->all(), $ids);
        $this->assertNotContains($agent->id, $ids);
    }
}
