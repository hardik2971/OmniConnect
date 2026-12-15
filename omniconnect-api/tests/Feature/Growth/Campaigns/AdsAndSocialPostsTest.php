<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Jobs\Campaigns\PublishSocialPost;
use App\Models\AdLead;
use App\Models\ConnectedAccount;
use App\Models\MediaUpload;
use App\Models\MetaAdAccount;
use App\Models\SocialPost;
use App\Services\Social\SocialPublisher;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Growth\GrowthTestCase;

class AdsAndSocialPostsTest extends GrowthTestCase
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
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $path = substr(strtok($r->url(), '?'), strlen('https://graph.facebook.com/v23.0/'));
            $this->calls[] = ['method' => $r->method(), 'path' => $path, 'data' => $r->data(), 'version' => explode('/', $r->url())[3]];
            if ($path === 'me/accounts') {
                return Http::response(['data' => [['id' => '777', 'name' => 'My Shop', 'access_token' => 'PAGE', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop']]]]);
            }

            return ($this->answer)($r->method(), $path, $r->data());
        });
        $this->createTenant();
        $this->inTenant(fn () => ConnectedAccount::create(['provider' => 'meta', 'external_id' => '1', 'access_token_encrypted' => 'USER', 'expires_at' => now()->addMonth()]));
    }

    private function posted(string $path): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && $c['path'] === $path));
    }

    public function test_ad_accounts_campaign_figures_and_switching(): void
    {
        $h = $this->authHeaders();
        $this->answer = fn ($method, $path, $d) => match (true) {
            $path === 'act_100' => Http::response(['id' => 'act_100', 'name' => 'Shop ads', 'currency' => 'INR', 'timezone_name' => 'Asia/Kolkata', 'business' => ['name' => 'Shop']]),
            $path === 'act_100/campaigns' => Http::response(['data' => [['id' => '11', 'name' => 'Diwali', 'status' => 'ACTIVE', 'effective_status' => 'ACTIVE', 'objective' => 'OUTCOME_ENGAGEMENT', 'adsets' => ['data' => [['daily_budget' => '50000']]]]]]),
            $path === 'act_100/insights' => Http::response(['data' => [['campaign_id' => '11', 'date_start' => now('Asia/Kolkata')->toDateString(), 'spend' => '250.50', 'impressions' => '1000', 'reach' => '800', 'inline_link_clicks' => '40', 'ctr' => '4.0',
                'actions' => [['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '10']]]]]),
            $path === '11' => Http::response(['id' => '11', 'account_id' => '100', 'objective' => 'X']),
            $path === '99' => Http::response(['id' => '99', 'account_id' => '555']),
            default => Http::response(['success' => true]),
        };
        $this->getJson('/api/v1/ads/campaigns', $h)->assertNotFound();
        $this->postJson('/api/v1/ads/accounts', ['external_id' => 'act_100'], $h)->assertCreated()->assertJsonPath('data.is_default', true);
        $row = $this->getJson('/api/v1/ads/campaigns?days=7', $h)->assertOk()->json('data.campaigns.0');
        $this->assertEquals([500, 250.5, 10, 25.05], [$row['daily_budget'], $row['figures']['spend'], $row['figures']['conversations'], $row['figures']['cost_per_conversation']]);

        $contact = $this->makeContact();
        $this->inTenant(fn () => AdLead::create(['contact_id' => $contact->id, 'message_id' => (string) Str::uuid(), 'source_type' => 'ad', 'referred_at' => now()]));
        $a = $this->getJson('/api/v1/ads/analytics?days=7', $h)->assertOk();
        $a->assertJsonCount(7, 'data.by_day')->assertJsonPath('data.by_day.6.conversations', 10)->assertJsonPath('data.by_day.0.conversations', 0)->assertJsonPath('data.funnel', ['chats' => 1, 'people' => 1, 'ordered' => 0]);

        $before = count($this->calls);
        $this->getJson('/api/v1/ads/campaigns?days=7', $h)->assertOk();
        $this->assertCount($before, $this->calls, 'kept for five minutes');
        $this->patchJson('/api/v1/ads/objects/11', ['is_on' => false], $h)->assertOk();
        $this->assertSame(['status' => 'PAUSED'], $this->posted('11')[0]['data']);
        $this->patchJson('/api/v1/ads/objects/99', ['is_on' => true], $h)->assertNotFound();
        $this->assertSame([], $this->posted('99'), 'an ad of another account is never touched');
        $this->deleteJson('/api/v1/ads/campaigns/99', [], $h)->assertNotFound();
    }

    public function test_a_new_ad_is_created_switched_off_and_cleaned_up_when_a_step_fails(): void
    {
        $h = $this->authHeaders();
        $account = $this->inTenant(fn () => MetaAdAccount::create(['external_id' => 'act_100', 'name' => 'Shop', 'currency' => 'INR', 'is_default' => true]));
        $fail = false;
        $this->answer = function ($method, $path) use (&$fail) {
            if ($path === 'act_100/ads' && $fail) {
                return Http::response(['error' => ['message' => 'No payment method', 'code' => 100]], 400);
            }

            return Http::response($path === 'act_100/adimages' ? ['images' => ['bytes' => ['hash' => 'HASH']]] : ['id' => str_replace('act_100/', 'id-', $path)]);
        };
        $body = fn () => ['account_id' => $account->id, 'name' => 'Summer', 'page_id' => '777', 'daily_budget' => 500, 'countries' => ['IN'], 'age_min' => 20, 'age_max' => 40, 'gender' => 'women',
            'special_ad_category' => null, 'headline' => 'Chat with us', 'text' => 'New arrivals', 'image' => UploadedFile::fake()->image('a.jpg', 600, 600)];
        $this->post('/api/v1/ads/campaigns', array_diff_key($body(), ['special_ad_category' => 1]), $h)->assertStatus(422);
        $this->post('/api/v1/ads/campaigns', $body(), $h)->assertCreated();
        foreach (['campaigns', 'adsets', 'ads'] as $what) {
            $this->assertSame('PAUSED', $this->posted("act_100/$what")[0]['data']['status'], $what);
        }
        $this->assertSame('v27.0', $this->posted('act_100/ads')[0]['version'], 'ads have a version of their own');
        $set = $this->posted('act_100/adsets')[0]['data'];
        $this->assertSame([50000, 'WHATSAPP', [2]], [$set['daily_budget'], $set['destination_type'], $set['targeting']['genders']]);

        $fail = true;
        $this->post('/api/v1/ads/campaigns', $body(), $h)->assertStatus(400);
        $this->assertSame('id-campaigns', collect($this->calls)->firstWhere('method', 'DELETE')['path']);

        $this->createTenant(['broadcast_manager']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/ads/accounts', $this->authHeaders())->assertOk()->assertJsonCount(0, 'data');
        $this->post('/api/v1/ads/campaigns', $body(), $this->authHeaders())->assertForbidden();
    }

    public function test_posts_go_to_each_place_once_and_videos_wait_for_instagram(): void
    {
        $h = $this->authHeaders();
        $media = fn (string $type) => $this->inTenant(fn () => MediaUpload::create(['disk' => 'public', 'path' => 'x', 'url' => 'https://files.test/a', 'media_type' => $type, 'original_name' => 'a', 'size' => 1]))->id;
        $state = 'FINISHED';
        $refuse = true;
        $this->answer = function ($method, $path) use (&$state, &$refuse) {
            return match (true) {
                $path === 'c1' => Http::response(['status_code' => $state]),
                $path === '888/media' => Http::response(['id' => 'c1']),
                $path === '777/photos' && $refuse => Http::response(['error' => ['message' => 'Page is restricted', 'code' => 368]], 400),
                default => Http::response(['id' => 'p1']),
            };
        };
        $both = [['type' => 'facebook', 'page_id' => '777', 'name' => 'My Shop'], ['type' => 'instagram', 'page_id' => '777', 'name' => 'myshop']];
        $this->getJson('/api/v1/social-posts/places', $h)->assertOk()->assertJsonCount(2, 'data')->assertDontSee('PAGE');
        $this->postJson('/api/v1/social-posts', ['text' => 'Hi', 'send' => 'now', 'targets' => $both], $h)->assertStatus(422); // Instagram needs a picture
        $this->postJson('/api/v1/social-posts', ['text' => 'Hi', 'send' => 'now', 'media_id' => $media('image'), 'targets' => $both], $h)->assertCreated()
            ->assertJsonPath('data.status', 'partly')->assertJsonPath('data.targets.0.error', 'Page is restricted')->assertJsonPath('data.targets.1.status', 'published');

        $state = 'IN_PROGRESS';
        Queue::fake();
        $post = $this->inTenant(fn () => SocialPost::create(['text' => 'Clip', 'media_id' => $media('video'), 'targets' => [$both[1]], 'status' => 'publishing']));
        $run = fn () => $this->inTenant(fn () => app(SocialPublisher::class)->run($post->fresh('media')));
        $run();
        Queue::assertPushed(PublishSocialPost::class, 1);
        $this->assertSame('publishing', $post->fresh()->status);
        $state = 'FINISHED';
        $run();
        $this->assertSame('published', $post->fresh()->status);
        $this->assertCount(2, $this->posted('888/media'), 'one for the picture, one for the video');

        $later = $this->postJson('/api/v1/social-posts', ['text' => 'Later', 'send' => 'schedule', 'scheduled_at' => now()->addHour()->toIso8601String(), 'targets' => [$both[0]]], $h)->assertCreated()->assertJsonPath('data.status', 'scheduled')->json('data.id');
        $this->artisan('social:publish-scheduled');
        $this->assertSame('scheduled', SocialPost::withoutGlobalScopes()->find($later)->status);
        $this->travel(61)->minutes();
        $this->artisan('social:publish-scheduled');
        $this->artisan('social:publish-scheduled');
        Queue::assertPushed(PublishSocialPost::class, 2);
    }
}
