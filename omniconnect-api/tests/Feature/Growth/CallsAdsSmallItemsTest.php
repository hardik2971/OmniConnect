<?php

namespace Tests\Feature\Growth;

use App\Models\ConnectedAccount;
use App\Models\MediaUpload;
use App\Models\MetaAdAccount;
use App\Models\MetaAdDraft;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\SocialPost;
use App\Services\AI\ClaudeClient;
use App\Services\Phone\PhoneAgent;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** Voice bot creativity, the phone call export, social post filters and counts, Meta ad sets / ads lists and ad drafts. */
class CallsAdsSmallItemsTest extends GrowthTestCase
{
    private array $calls = [];

    /** @var callable */
    private $answer;

    protected function setUp(): void
    {
        parent::setUp();
        // The real client on faked requests, so paths and fields are what Meta would get.
        $this->app->forgetInstance(WhatsAppCloudService::class);
        $this->app->bind(WhatsAppCloudService::class, fn ($app) => $app->build(WhatsAppCloudService::class));
        config(['services.meta.graph_url' => 'https://graph.facebook.com', 'services.meta.graph_version' => 'v23.0', 'services.meta.ads_version' => 'v27.0', 'services.meta.app_id' => 'a', 'services.meta.app_secret' => 's']);
        $this->answer = fn () => Http::response(['success' => true]);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $path = substr(strtok($r->url(), '?'), strlen('https://graph.facebook.com/v27.0/'));
            $this->calls[] = ['method' => $r->method(), 'path' => $path, 'data' => $r->data()];

            return ($this->answer)($r->method(), $path, $r->data());
        });
        $this->createTenant();
        $this->inTenant(fn () => ConnectedAccount::create(['provider' => 'meta', 'external_id' => '1', 'access_token_encrypted' => 'USER', 'expires_at' => now()->addMonth()]));
    }

    public function test_a_voice_bot_keeps_its_creativity_and_uses_it_when_it_answers(): void
    {
        $h = $this->authHeaders();
        $body = ['name' => 'Reception', 'voice' => 'Polly.Joanna-Neural', 'greeting' => 'Hello, this is an automated assistant.', 'instructions' => 'Answer questions.'];
        $id = $this->postJson('/api/v1/phone/voice-bots', $body, $h)->assertCreated()->assertJsonPath('data.temperature', 0.4)->json('data.id');
        $this->patchJson("/api/v1/phone/voice-bots/$id", ['temperature' => 1.5], $h)->assertStatus(422);
        $this->patchJson("/api/v1/phone/voice-bots/$id", ['temperature' => 0.8], $h)->assertOk()->assertJsonPath('data.temperature', 0.8);
        $this->getJson('/api/v1/phone/voice-bots?is_active=1', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/phone/voice-bots?is_active=0', $h)->assertOk()->assertJsonCount(0, 'data');

        $used = new \ArrayObject;
        $this->app->instance(ClaudeClient::class, new class($used) extends ClaudeClient
        {
            public function __construct(private \ArrayObject $used) {}

            public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
            {
                $this->used[] = $temperature;

                return 'We open at nine.';
            }
        });
        $answer = $this->inTenant(function () use ($id) {
            $line = PhoneLine::create(['number' => '+14155550123', 'name' => 'Main', 'status' => 'connected', 'voice_bot_id' => $id]);
            $call = PhoneCall::create(['phone_line_id' => $line->id, 'voice_bot_id' => $id, 'direction' => 'inbound', 'from_number' => '+14155550199', 'to_number' => $line->number, 'status' => 'in_progress']);

            return app(PhoneAgent::class)->answer($call, 'When do you open?');
        });
        $this->assertSame('We open at nine.', $answer['text']);
        $this->assertSame([0.8], $used->getArrayCopy());
    }

    public function test_phone_calls_export_as_csv_with_the_list_filters(): void
    {
        $this->inTenant(function () {
            $line = PhoneLine::create(['number' => '+14155550123', 'name' => 'Main', 'status' => 'connected']);
            PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'inbound', 'from_number' => '+14155550111', 'to_number' => $line->number, 'status' => 'completed', 'duration_seconds' => 75]);
            PhoneCall::create(['phone_line_id' => $line->id, 'direction' => 'outbound', 'from_number' => $line->number, 'to_number' => '+14155550222', 'status' => 'no_answer']);
        });
        $r = $this->get('/api/v1/phone/calls/export?direction=inbound', $this->authHeaders())->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('Content-Type'));
        $csv = $r->getContent();
        $this->assertStringContainsString('Phone,Direction,Status', $csv);
        $this->assertStringContainsString('+14155550111', $csv);
        $this->assertStringNotContainsString('+14155550222', $csv, 'the direction filter applies');
        $this->get('/api/v1/phone/calls/export?status=nope', $this->authHeaders())->assertStatus(422);
    }

    public function test_social_posts_filter_by_channel_and_count_by_status(): void
    {
        $h = $this->authHeaders();
        $fb = ['type' => 'facebook', 'page_id' => '777', 'name' => 'My Shop'];
        $ig = ['type' => 'instagram', 'page_id' => '777', 'name' => 'myshop'];
        $this->inTenant(function () use ($fb, $ig) {
            SocialPost::create(['text' => 'Only Facebook', 'targets' => [$fb], 'status' => 'draft']);
            SocialPost::create(['text' => 'Both', 'targets' => [$fb, $ig], 'status' => 'published']);
            SocialPost::create(['text' => 'Only Instagram', 'targets' => [$ig], 'status' => 'failed']);
        });
        $this->getJson('/api/v1/social-posts?channel=instagram', $h)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/social-posts?channel=facebook&status=draft', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.text', 'Only Facebook');
        $this->getJson('/api/v1/social-posts?channel=tiktok', $h)->assertStatus(422);
        $this->getJson('/api/v1/social-posts/counts', $h)->assertOk()->assertJsonPath('data.all', 3)->assertJsonPath('data.draft', 1)->assertJsonPath('data.scheduled', 0);
        $this->getJson('/api/v1/social-posts/counts?channel=instagram', $h)->assertOk()->assertJsonPath('data.all', 2)->assertJsonPath('data.draft', 0)->assertJsonPath('data.failed', 1);
    }

    public function test_ad_sets_and_ads_of_the_whole_account(): void
    {
        $h = $this->authHeaders();
        $this->inTenant(fn () => MetaAdAccount::create(['external_id' => 'act_100', 'name' => 'Shop', 'currency' => 'INR', 'is_default' => true]));
        $this->answer = fn ($method, $path, $d) => match ($path) {
            'act_100/adsets' => Http::response(['data' => [['id' => '21', 'name' => 'India 20-40', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'daily_budget' => '50000', 'campaign' => ['id' => '11', 'name' => 'Diwali']]]]),
            'act_100/ads' => Http::response(['data' => [['id' => '31', 'name' => 'Ad 1', 'status' => 'PAUSED', 'effective_status' => 'PAUSED', 'campaign' => ['id' => '11', 'name' => 'Diwali'], 'adset' => ['id' => '21', 'name' => 'India 20-40'],
                'creative' => ['title' => 'Chat with us', 'thumbnail_url' => 'https://t.test/a.jpg']]]]),
            'act_100/insights' => Http::response(['data' => [['adset_id' => '21', 'ad_id' => '31', 'spend' => '100', 'inline_link_clicks' => '25', 'ctr' => '2.5', 'reach' => '900',
                'actions' => [['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '4']]]]]),
            default => Http::response(['data' => []]),
        };
        $set = $this->getJson('/api/v1/ads/ad-sets?days=7', $h)->assertOk()->json('data.ad_sets.0');
        $this->assertEquals(['21', 'Diwali', 500, true, 4, 25.0, 25, 2.5], [$set['id'], $set['campaign']['name'], $set['daily_budget'], $set['is_on'], $set['figures']['conversations'], $set['figures']['cost_per_conversation'], $set['figures']['link_clicks'], $set['figures']['ctr']]);
        $this->assertSame('adset', collect($this->calls)->firstWhere('path', 'act_100/insights')['data']['level']);

        $ad = $this->getJson('/api/v1/ads/ads?days=7', $h)->assertOk()->json('data.ads.0');
        $this->assertEquals(['31', 'paused', 'India 20-40', 'Chat with us', 100.0], [$ad['id'], $ad['status'], $ad['ad_set']['name'], $ad['title'], $ad['figures']['spend']]);
        $this->assertTrue(collect($this->calls)->contains(fn ($c) => $c['path'] === 'act_100/insights' && ($c['data']['level'] ?? null) === 'ad'));
    }

    public function test_an_ad_draft_is_kept_here_and_becomes_an_ad_from_its_saved_picture(): void
    {
        $h = $this->authHeaders();
        Storage::fake('public');
        $account = $this->inTenant(fn () => MetaAdAccount::create(['external_id' => 'act_100', 'name' => 'Shop', 'currency' => 'INR', 'is_default' => true]));
        Storage::disk('public')->put('ads/a.jpg', UploadedFile::fake()->image('a.jpg', 600, 600)->getContent());
        $media = $this->inTenant(fn () => MediaUpload::create(['disk' => 'public', 'path' => 'ads/a.jpg', 'media_type' => 'image', 'original_name' => 'a.jpg', 'size' => 1]));

        $draft = $this->postJson('/api/v1/ads/drafts', ['name' => 'Summer', 'media_id' => $media->id, 'data' => ['account_id' => $account->id, 'headline' => 'Chat with us', 'countries' => ['IN'], 'secret' => 'x']], $h)
            ->assertCreated()->assertJsonPath('data.media.id', $media->id)->assertJsonPath('data.data.headline', 'Chat with us')->assertJsonMissingPath('data.data.secret')->json('data.id');
        $this->assertSame([], $this->calls, 'a draft is never sent to Meta');
        $this->patchJson("/api/v1/ads/drafts/$draft", ['data' => ['account_id' => $account->id, 'headline' => 'Chat now', 'countries' => ['in']]], $h)->assertStatus(422);
        $this->patchJson("/api/v1/ads/drafts/$draft", ['data' => ['account_id' => $account->id, 'headline' => 'Chat now', 'text' => 'New arrivals']], $h)->assertOk()->assertJsonPath('data.data.text', 'New arrivals');
        $this->getJson('/api/v1/ads/drafts', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Summer');

        $this->answer = fn ($method, $path) => Http::response($path === 'act_100/adimages' ? ['images' => ['bytes' => ['hash' => 'HASH']]] : ['id' => str_replace('act_100/', 'id-', $path)]);
        $body = ['account_id' => $account->id, 'name' => 'Summer', 'page_id' => '777', 'daily_budget' => 500, 'countries' => ['IN'], 'age_min' => 20, 'age_max' => 40,
            'special_ad_category' => null, 'headline' => 'Chat now', 'text' => 'New arrivals'];
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(422); // no picture at all
        $this->answer = function ($method, $path) {
            return match ($path) {
                'me/accounts' => Http::response(['data' => [['id' => '777', 'name' => 'My Shop', 'access_token' => 'PAGE']]]),
                'act_100/adimages' => Http::response(['images' => ['bytes' => ['hash' => 'HASH']]]),
                default => Http::response(['id' => str_replace('act_100/', 'id-', $path)]),
            };
        };
        $this->postJson('/api/v1/ads/campaigns', $body + ['media_id' => $media->id, 'draft_id' => $draft], $h)->assertCreated()->assertJsonPath('data.id', 'id-campaigns');
        $image = collect($this->calls)->firstWhere('path', 'act_100/adimages')['data']['bytes'];
        $this->assertSame(base64_encode(Storage::disk('public')->get('ads/a.jpg')), $image, 'the saved picture is what Meta gets');
        $this->assertSame(0, $this->inTenant(fn () => MetaAdDraft::count()), 'the draft is gone once the ad exists');

        $this->createTenant(['broadcast_manager']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/ads/drafts', $this->authHeaders())->assertForbidden();
    }
}
