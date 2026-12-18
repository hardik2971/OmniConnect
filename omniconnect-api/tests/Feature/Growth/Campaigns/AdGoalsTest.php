<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Models\AdLead;
use App\Models\ConnectedAccount;
use App\Models\Contact;
use App\Models\MediaUpload;
use App\Models\MetaAdAccount;
use App\Models\MetaAdDraft;
use App\Models\MetaLeadForm;
use App\Models\User;
use App\Services\Connectors\OAuthAccountService;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Growth\GrowthTestCase;

/** Meta campaigns for every goal: payloads, budgets, several ad sets and ads, failures, drafts, estimates, lead forms and leads. */
class AdGoalsTest extends GrowthTestCase
{
    private array $calls = [];

    /** @var callable */
    private $answer;

    private array $fail = [];

    private MetaAdAccount $account;

    private array $media = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(WhatsAppCloudService::class);
        $this->app->bind(WhatsAppCloudService::class, fn ($app) => $app->build(WhatsAppCloudService::class));
        config(['services.meta.graph_url' => 'https://graph.facebook.com', 'services.meta.graph_version' => 'v23.0', 'services.meta.ads_version' => 'v27.0', 'services.meta.app_id' => 'a', 'services.meta.app_secret' => 'test-app-secret']);
        Http::preventStrayRequests();
        $this->answer = fn () => null;
        Http::fake(function ($r) {
            $path = substr(strtok($r->url(), '?'), strlen('https://graph.facebook.com/v27.0/'));
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
            $this->calls[] = ['method' => $r->method(), 'path' => $path, 'data' => $r->method() === 'GET' ? $query : $r->data(), 'token' => $r->header('Authorization')[0] ?? null];
            if ($answer = ($this->answer)($r->method(), $path, $query)) {
                return $answer;
            }
            foreach ($this->fail as $n => [$method, $p, $nth]) {
                if ($method === $r->method() && $p === $path && --$this->fail[$n][2] === 0) {
                    return Http::response(['error' => ['message' => "Refused $path", 'code' => 100]], 400);
                }
            }

            return match (true) {
                $path === 'me/accounts' => Http::response(['data' => [['id' => '777', 'name' => 'My Shop', 'access_token' => 'PAGE', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop']]]]),
                $path === 'act_100/adimages' => Http::response(['images' => ['bytes' => ['hash' => 'HASH'.(count($this->posted('act_100/adimages')) - 1)]]]),
                $path === 'act_100/advideos' => Http::response(['id' => 'VID1']),
                $path === 'VID1/thumbnails' => Http::response(['data' => [['uri' => 'https://x.test/t1.jpg', 'is_preferred' => false], ['uri' => 'https://x.test/t2.jpg', 'is_preferred' => true]]]),
                $r->method() === 'DELETE' => Http::response(['success' => true]),
                $r->method() === 'POST' => Http::response(['id' => str_replace('act_100/', 'id-', $path).'-'.(count($this->posted($path)) - 1)]),
                default => Http::response(['data' => []]),
            };
        });
        $this->createTenant();
        $this->inTenant(fn () => ConnectedAccount::create(['provider' => 'meta', 'external_id' => '1', 'access_token_encrypted' => 'USER', 'expires_at' => now()->addMonth()]));
        $this->account = $this->inTenant(fn () => MetaAdAccount::create(['external_id' => 'act_100', 'name' => 'Shop', 'currency' => 'INR', 'is_default' => true]));
        Storage::fake('public');
        foreach (['a' => 'image', 'b' => 'image', 'v' => 'video'] as $name => $type) {
            Storage::disk('public')->put("ads/$name", $type === 'image' ? UploadedFile::fake()->image('a.jpg', 600, 600)->getContent() : 'VIDEO-BYTES');
            $this->media[$name] = $this->inTenant(fn () => MediaUpload::create(['disk' => 'public', 'path' => "ads/$name", 'media_type' => $type, 'original_name' => "$name.".($type === 'image' ? 'jpg' : 'mp4'), 'size' => 1]))->id;
        }
    }

    private function posted(string $path): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && $c['path'] === $path));
    }

    private function body(string $objective, array $patch = []): array
    {
        return array_replace_recursive([
            'account_id' => $this->account->id, 'name' => 'Summer', 'objective' => $objective, 'page_id' => '777', 'special_ad_category' => null,
            'budget' => ['level' => 'ad_set', 'type' => 'daily', 'bid_strategy' => 'lowest_cost'],
            'ad_sets' => [['name' => 'Summer', 'countries' => ['IN'], 'age_min' => 20, 'age_max' => 40, 'gender' => 'women', 'budget' => 500,
                'ads' => [['name' => 'Summer', 'media_id' => $this->media['a'], 'text' => 'New arrivals', 'headline' => 'Chat with us', 'link' => 'https://shop.test/summer']]]],
        ], $patch);
    }

    public function test_click_to_whatsapp_sends_exactly_what_it_did_before_by_both_ways(): void
    {
        $h = $this->authHeaders();
        $golden = [
            'act_100/campaigns' => ['name' => 'Summer', 'objective' => 'OUTCOME_ENGAGEMENT', 'status' => 'PAUSED', 'is_adset_budget_sharing_enabled' => false, 'special_ad_categories' => []],
            'act_100/adsets' => ['name' => 'Summer', 'campaign_id' => 'id-campaigns-0', 'status' => 'PAUSED', 'daily_budget' => 50000, 'billing_event' => 'IMPRESSIONS',
                'optimization_goal' => 'CONVERSATIONS', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'destination_type' => 'WHATSAPP', 'promoted_object' => ['page_id' => '777'],
                'targeting' => ['geo_locations' => ['countries' => ['IN']], 'age_min' => 20, 'age_max' => 40, 'genders' => [2], 'targeting_automation' => ['advantage_audience' => 0]]],
            'act_100/adcreatives' => ['name' => 'Summer', 'object_story_spec' => ['page_id' => '777', 'link_data' => [
                'link' => 'https://api.whatsapp.com/send', 'message' => 'New arrivals', 'name' => 'Chat with us', 'image_hash' => 'HASH0',
                'call_to_action' => ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP']]]]],
            'act_100/ads' => ['name' => 'Summer', 'adset_id' => 'id-adsets-0', 'creative' => ['creative_id' => 'id-adcreatives-0'], 'status' => 'PAUSED'],
        ];
        $this->post('/api/v1/ads/campaigns', ['account_id' => $this->account->id, 'name' => 'Summer', 'page_id' => '777', 'daily_budget' => 500, 'countries' => ['IN'], 'age_min' => 20, 'age_max' => 40,
            'gender' => 'women', 'special_ad_category' => '', 'headline' => 'Chat with us', 'text' => 'New arrivals', 'image' => UploadedFile::fake()->image('a.jpg', 600, 600)], $h)->assertCreated();
        foreach ($golden as $path => $payload) {
            $this->assertSame($payload, $this->posted($path)[0]['data'], "first form: $path");
        }

        $this->calls = [];
        $body = $this->body('whatsapp');
        unset($body['ad_sets'][0]['ads'][0]['link']);
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertCreated()->assertJsonPath('data.id', 'id-campaigns-0')->assertJsonPath('data.ad_sets.0.ads.0', 'id-ads-0');
        foreach ($golden as $path => $payload) {
            $this->assertSame($payload, $this->posted($path)[0]['data'], "whole campaign: $path");
        }
    }

    public function test_each_goal_maps_to_its_objective_destination_and_button(): void
    {
        $h = $this->authHeaders();
        $this->answer = fn ($m, $path) => match ($path) {
            'act_100/adspixels' => Http::response(['data' => [['id' => '55555', 'name' => 'Shop pixel']]]),
            '99999' => Http::response(['id' => '99999', 'page' => ['id' => '777']]), // the lead form is the Page's
            default => null,
        };
        $this->getJson('/api/v1/ads/pixels?account_id='.$this->account->id, $h)->assertOk()->assertJsonPath('data.0', ['id' => '55555', 'name' => 'Shop pixel']);

        $cases = [
            'traffic' => [[], 'OUTCOME_TRAFFIC', 'LINK_CLICKS', 'WEBSITE', null, ['type' => 'SHOP_NOW', 'value' => ['link' => 'https://shop.test/summer']], 'https://shop.test/summer'],
            'leads' => [['lead_form_id' => '99999'], 'OUTCOME_LEADS', 'LEAD_GENERATION', 'ON_AD', ['page_id' => '777'], ['type' => 'SIGN_UP', 'value' => ['lead_gen_form_id' => '99999']], 'https://fb.me/'],
            'sales' => [['pixel_id' => '55555', 'conversion_event' => 'ADD_TO_CART'], 'OUTCOME_SALES', 'OFFSITE_CONVERSIONS', 'WEBSITE', ['pixel_id' => '55555', 'custom_event_type' => 'ADD_TO_CART'], ['type' => 'SHOP_NOW', 'value' => ['link' => 'https://shop.test/summer']], 'https://shop.test/summer'],
            'messenger' => [[], 'OUTCOME_ENGAGEMENT', 'CONVERSATIONS', 'MESSENGER', ['page_id' => '777'], ['type' => 'MESSAGE_PAGE', 'value' => ['app_destination' => 'MESSENGER']], 'https://fb.com/messenger_doc/'],
            'instagram' => [[], 'OUTCOME_ENGAGEMENT', 'CONVERSATIONS', 'INSTAGRAM_DIRECT', ['page_id' => '777'], ['type' => 'INSTAGRAM_MESSAGE', 'value' => ['app_destination' => 'INSTAGRAM_DIRECT']], 'https://www.instagram.com/myshop'],
            'awareness' => [[], 'OUTCOME_AWARENESS', 'REACH', null, null, ['type' => 'LEARN_MORE', 'value' => ['link' => 'https://shop.test/summer']], 'https://shop.test/summer'],
        ];
        foreach ($cases as $goal => [$extra, $objective, $optimization, $destination, $promoted, $cta, $link]) {
            $this->calls = [];
            $body = $this->body($goal, $extra);
            $body['ad_sets'][0]['ads'][0]['cta'] = $cta['type'];
            $body['ad_sets'][0]['ads'][0]['url_tags'] = '?utm_source=facebook&utm_campaign=summer';
            $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertCreated();
            $this->assertSame($objective, $this->posted('act_100/campaigns')[0]['data']['objective'], $goal);
            $set = $this->posted('act_100/adsets')[0]['data'];
            $this->assertSame([$optimization, 'IMPRESSIONS', $destination, $promoted], [$set['optimization_goal'], $set['billing_event'], $set['destination_type'] ?? null, $set['promoted_object'] ?? null], $goal);
            $creative = $this->posted('act_100/adcreatives')[0]['data'];
            $story = $creative['object_story_spec'];
            $this->assertSame([$cta, $link, '888', 'utm_source=facebook&utm_campaign=summer'], [$story['link_data']['call_to_action'], $story['link_data']['link'], $story['instagram_user_id'], $creative['url_tags']], $goal);
        }
        $this->assertSame(1, $this->inTenant(fn () => MetaLeadForm::where('form_id', '99999')->count()), 'the form of a lead campaign brings its leads here');

        // A button that does not fit the goal, and a website goal without a link.
        $body = $this->body('traffic');
        $body['ad_sets'][0]['ads'][0]['cta'] = 'WHATSAPP_MESSAGE';
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.ads.0.cta');
        $body = $this->body('sales', ['pixel_id' => '55555']);
        unset($body['ad_sets'][0]['ads'][0]['link']);
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.ads.0.link');
        $this->postJson('/api/v1/ads/campaigns', $this->body('leads'), $h)->assertStatus(422)->assertJsonValidationErrors('lead_form_id');
    }

    public function test_budgets_on_the_campaign_or_the_ad_sets_daily_or_lifetime_and_cost_cap(): void
    {
        $h = $this->authHeaders();
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['budget' => ['level' => 'campaign', 'type' => 'daily', 'amount' => 1000, 'bid_strategy' => 'cost_cap', 'bid_amount' => 12.5]]), $h)->assertCreated();
        $campaign = $this->posted('act_100/campaigns')[0]['data'];
        $set = $this->posted('act_100/adsets')[0]['data'];
        $this->assertSame([100000, 'COST_CAP'], [$campaign['daily_budget'], $campaign['bid_strategy']]);
        $this->assertArrayNotHasKey('is_adset_budget_sharing_enabled', $campaign);
        $this->assertSame([false, false, false, 1250], [isset($set['daily_budget']), isset($set['lifetime_budget']), isset($set['bid_strategy']), $set['bid_amount']]);

        $this->calls = [];
        $ends = now()->addDays(10)->toIso8601String();
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['budget' => ['type' => 'lifetime'], 'ends_at' => $ends]), $h)->assertCreated();
        $campaign = $this->posted('act_100/campaigns')[0]['data'];
        $set = $this->posted('act_100/adsets')[0]['data'];
        $this->assertSame([false, false], [$campaign['is_adset_budget_sharing_enabled'], isset($campaign['lifetime_budget'])]);
        $this->assertSame([50000, 'LOWEST_COST_WITHOUT_CAP', $ends], [$set['lifetime_budget'], $set['bid_strategy'], $set['end_time']]);
        $this->assertArrayNotHasKey('bid_amount', $set);

        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['budget' => ['type' => 'lifetime']]), $h)->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['budget' => ['bid_strategy' => 'cost_cap']]), $h)->assertStatus(422)->assertJsonValidationErrors('budget.bid_amount');
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['budget' => ['level' => 'campaign']]), $h)->assertStatus(422)->assertJsonValidationErrors('budget.amount');
        $body = $this->body('traffic');
        unset($body['ad_sets'][0]['budget']);
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.budget');
    }

    public function test_several_ad_sets_and_ads_with_pictures_and_a_video(): void
    {
        $h = $this->authHeaders();
        $ad = fn (string $media, array $x = []) => ['media_id' => $this->media[$media], 'text' => 'Hi', 'headline' => 'Hello', 'link' => 'https://shop.test'] + $x;
        $body = $this->body('traffic');
        $body['ad_sets'] = [
            ['name' => 'India', 'countries' => ['IN'], 'age_min' => 18, 'age_max' => 30, 'budget' => 300, 'ads' => [$ad('a'), $ad('v', ['description' => 'Free delivery'])]],
            ['name' => 'Gulf', 'countries' => ['AE', 'SA'], 'age_min' => 25, 'age_max' => 65, 'budget' => 700, 'ads' => [$ad('a', ['name' => 'Gulf picture']), $ad('b')]],
        ];
        $res = $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertCreated();
        $res->assertJsonPath('data.ad_sets.0.ads', ['id-ads-0', 'id-ads-1'])->assertJsonPath('data.ad_sets.1.id', 'id-adsets-1');
        $this->assertCount(2, $this->posted('act_100/adimages'), 'a picture used twice is uploaded once');
        $this->assertCount(1, $this->posted('act_100/advideos'));
        $sets = array_column($this->posted('act_100/adsets'), 'data');
        $this->assertSame([[30000, ['IN']], [70000, ['AE', 'SA']]], array_map(fn ($s) => [$s['daily_budget'], $s['targeting']['geo_locations']['countries']], $sets));
        $this->assertArrayNotHasKey('genders', $sets[0]['targeting']);
        $creatives = array_column($this->posted('act_100/adcreatives'), 'data');
        $this->assertSame(['India – ad 1', 'India – ad 2', 'Gulf picture', 'Gulf – ad 2'], array_column($creatives, 'name'));
        $video = $creatives[1]['object_story_spec']['video_data'];
        $this->assertSame(['VID1', 'https://x.test/t2.jpg', 'Free delivery', ['type' => 'LEARN_MORE', 'value' => ['link' => 'https://shop.test']]], [$video['video_id'], $video['image_url'], $video['link_description'], $video['call_to_action']]);
        $this->assertSame(['id-adsets-0', 'id-adsets-0', 'id-adsets-1', 'id-adsets-1'], array_column(array_column($this->posted('act_100/ads'), 'data'), 'adset_id'));

        // A video with its own cover picture does not wait for Meta's.
        $this->calls = [];
        $body['ad_sets'] = [['name' => 'One', 'countries' => ['IN'], 'age_min' => 18, 'age_max' => 30, 'budget' => 300, 'ads' => [$ad('v', ['cover_media_id' => $this->media['b']])]]];
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertCreated();
        $this->assertSame('HASH0', $this->posted('act_100/adcreatives')[0]['data']['object_story_spec']['video_data']['image_hash']);
        $this->assertFalse(collect($this->calls)->contains('path', 'VID1/thumbnails'));
    }

    public function test_a_refused_ad_names_its_place_and_the_campaign_is_removed_or_reported(): void
    {
        $h = $this->authHeaders();
        $draft = $this->postJson('/api/v1/ads/drafts', ['name' => 'Summer', 'data' => ['version' => 2, 'objective' => 'traffic']], $h)->json('data.id');
        $body = $this->body('traffic') + ['draft_id' => $draft];
        $body['ad_sets'][] = ['name' => 'Gulf', 'countries' => ['AE'], 'age_min' => 25, 'age_max' => 65, 'budget' => 700,
            'ads' => [['media_id' => $this->media['a'], 'text' => 'Hi', 'headline' => 'Hello', 'link' => 'https://shop.test'], ['name' => 'Second', 'media_id' => $this->media['b'], 'text' => 'Hi', 'headline' => 'Hello', 'link' => 'https://shop.test']]];
        $this->fail = [['POST', 'act_100/ads', 3]];
        $res = $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(400);
        $res->assertJsonPath('failed.path', 'ad_sets.1.ads.1')->assertJsonPath('failed.object', 'ad')->assertJsonPath('failed.name', 'Second')
            ->assertJsonPath('cleaned_up', true)->assertJsonPath('leftover_campaign_id', null)->assertJsonPath('errors', ['ad_sets.1.ads.1' => ['Refused act_100/ads']]);
        $this->assertStringContainsString('Ad “Second”: Refused act_100/ads', $res->json('message'));
        $this->assertSame('id-campaigns-0', collect($this->calls)->firstWhere('method', 'DELETE')['path']);
        $this->assertSame(1, $this->inTenant(fn () => MetaAdDraft::count()), 'the draft stays for another try');

        // The removal fails too: the leftover campaign is named.
        $this->calls = [];
        $this->fail = [['POST', 'act_100/adsets', 2], ['DELETE', 'id-campaigns-0', 1]];
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(400)->assertJsonPath('failed.path', 'ad_sets.1')->assertJsonPath('failed.object', 'ad_set')
            ->assertJsonPath('cleaned_up', false)->assertJsonPath('leftover_campaign_id', 'id-campaigns-0');

        // A refused picture: nothing was made yet.
        $this->calls = [];
        $this->fail = [['POST', 'act_100/adimages', 1]];
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(400)->assertJsonPath('failed.path', 'ad_sets.0.ads.0.media')->assertJsonPath('cleaned_up', false);
        $this->assertSame([], $this->posted('act_100/campaigns'));

        $this->fail = [];
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertCreated();
        $this->assertSame(0, $this->inTenant(fn () => MetaAdDraft::count()), 'the draft is gone once the campaign exists');
    }

    public function test_a_whole_campaign_draft_keeps_its_ad_sets_and_files(): void
    {
        $h = $this->authHeaders();
        $data = ['version' => 2, 'objective' => 'leads', 'account_id' => $this->account->id, 'page_id' => '777', 'lead_form_id' => '99999',
            'budget' => ['level' => 'campaign', 'type' => 'lifetime', 'amount' => '5000', 'bid_strategy' => 'cost_cap', 'bid_amount' => '40'], 'ends_at' => '2027-01-31T10:00',
            'ad_sets' => [['name' => 'India', 'countries' => ['IN'], 'age_min' => '18', 'age_max' => '40', 'gender' => 'all', 'secret' => 'x',
                'ads' => [['name' => 'Ad', 'media_id' => $this->media['v'], 'cover_media_id' => $this->media['b'], 'text' => 'Hi', 'headline' => 'Hello', 'cta' => 'SIGN_UP']]]]];
        $res = $this->postJson('/api/v1/ads/drafts', ['name' => 'Leads', 'media_id' => $this->media['v'], 'data' => $data], $h)->assertCreated();
        $res->assertJsonPath('data.objective', 'leads')->assertJsonPath('data.data.budget.bid_amount', '40')->assertJsonPath('data.data.ad_sets.0.ads.0.cta', 'SIGN_UP')
            ->assertJsonMissingPath('data.data.ad_sets.0.secret')->assertJsonPath('data.files.'.$this->media['v'].'.media_type', 'video')->assertJsonPath('data.files.'.$this->media['b'].'.file_name', 'b.jpg');
        $this->assertSame([], $this->calls, 'a draft is never sent to Meta');
        $id = $res->json('data.id');
        $this->getJson("/api/v1/ads/drafts/$id", $h)->assertOk()->assertJsonPath('data.data.ad_sets.0.ads.0.media_id', $this->media['v']);
        $this->patchJson("/api/v1/ads/drafts/$id", ['data' => ['version' => 2, 'objective' => 'nope']], $h)->assertStatus(422);
        $two = ['version' => 2, 'ad_sets' => [['ads' => [['text' => 'first, no name'], ['name' => 'Second', 'text' => 'second']]]]];
        $this->patchJson("/api/v1/ads/drafts/$id", ['data' => $two], $h)->assertOk()->assertJsonPath('data.data.ad_sets.0.ads.0.text', 'first, no name')->assertJsonPath('data.data.ad_sets.0.ads.1.name', 'Second');

        // A file of another workspace can't be used, in a draft or in a campaign.
        $mine = $this->business;
        [, $other] = $this->createTenant();
        $this->business = $mine;
        $theirs = Tenant::run($other->id, fn () => MediaUpload::create(['disk' => 'public', 'path' => 'ads/a', 'media_type' => 'image', 'original_name' => 'x.jpg', 'size' => 1]))->id;
        $this->patchJson("/api/v1/ads/drafts/$id", ['data' => ['ad_sets' => [['ads' => [['media_id' => $theirs]]]]]], $h)->assertStatus(422);
        $body = $this->body('traffic');
        $body['ad_sets'][0]['ads'][0]['media_id'] = $theirs;
        $this->postJson('/api/v1/ads/campaigns', $body, $h)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.ads.0.media_id');
    }

    public function test_estimate_of_daily_results_or_not_available(): void
    {
        $h = $this->authHeaders();
        $this->answer = fn ($m, $path) => $path === 'act_100/delivery_estimate' ? Http::response(['data' => [[
            'estimate_mau_lower_bound' => 120000, 'estimate_mau_upper_bound' => 150000, 'estimate_ready' => true,
            'daily_outcomes_curve' => [['spend' => 0, 'reach' => 0, 'impressions' => 0, 'actions' => 0], ['spend' => 40000, 'reach' => 4000, 'impressions' => 6000, 'actions' => 20], ['spend' => 60000, 'reach' => 5000, 'impressions' => 8000, 'actions' => 30]],
        ]]]) : null;
        $body = ['account_id' => $this->account->id, 'objective' => 'leads', 'page_id' => '777', 'countries' => ['IN'], 'age_min' => 18, 'age_max' => 40, 'gender' => 'men', 'daily_budget' => 500];
        $this->postJson('/api/v1/ads/estimate', $body, $h)->assertOk()->assertJsonPath('data.available', true)
            ->assertJsonPath('data.audience', ['lower' => 120000, 'upper' => 150000])->assertJsonPath('data.daily', ['reach' => 4500, 'impressions' => 7000, 'results' => 25]);
        $q = collect($this->calls)->firstWhere('path', 'act_100/delivery_estimate')['data'];
        $this->assertSame(['LEAD_GENERATION', ['page_id' => '777'], [1]], [$q['optimization_goal'], json_decode($q['promoted_object'], true), json_decode($q['targeting_spec'], true)['genders']]);

        $this->answer = fn ($m, $path) => $path === 'act_100/delivery_estimate' ? Http::response(['error' => ['message' => 'Not supported', 'code' => 100]], 400) : null;
        $this->postJson('/api/v1/ads/estimate', $body, $h)->assertOk()->assertJsonPath('data.available', false);
    }

    public function test_permissions_each_goal_still_needs(): void
    {
        $h = $this->authHeaders();
        $this->answer = fn ($m, $path) => $path === 'me/permissions' ? Http::response(['data' => array_map(fn ($p) => ['permission' => $p, 'status' => 'granted'],
            ['ads_management', 'ads_read', 'pages_show_list', 'pages_read_engagement', 'pages_manage_ads', 'pages_manage_metadata'])]) : null;
        $res = $this->getJson('/api/v1/ads/permissions', $h)->assertOk()->assertJsonPath('data.connected', true)->assertJsonPath('data.checked', true);
        $res->assertJsonPath('data.goals.traffic.missing', [])->assertJsonPath('data.goals.leads.missing', ['leads_retrieval'])->assertJsonPath('data.goals.instagram.missing', ['instagram_basic']);
        $this->inTenant(fn () => ConnectedAccount::query()->delete());
        $this->getJson('/api/v1/ads/permissions', $h)->assertOk()->assertJsonPath('data.connected', false)->assertJsonPath('data.goals.leads.missing', null);
        parse_str((string) parse_url($this->inTenant(fn () => app(OAuthAccountService::class)->authUrl('meta', User::first())), PHP_URL_QUERY), $q);
        $this->assertContains('leads_retrieval', explode(',', $q['scope']), 'signing in again asks for it');
    }

    public function test_lead_forms_and_their_leads_by_webhook_and_by_check(): void
    {
        $h = $this->authHeaders();
        $this->answer = function ($m, $path) {
            return match ("$m $path") {
                'GET 777/leadgen_forms' => Http::response(['data' => [['id' => '99999', 'name' => 'Quote form', 'status' => 'ACTIVE', 'leads_count' => 4]]]),
                'GET 777/subscribed_apps' => Http::response(['data' => [['id' => 'a', 'subscribed_fields' => ['messages', 'feed']], ['id' => 'other', 'subscribed_fields' => ['leadgen']]]]),
                'POST 777/leadgen_forms' => Http::response(['id' => '12345']),
                'GET L1' => Http::response(['id' => 'L1', 'created_time' => '2026-12-17T10:00:00+0000', 'ad_id' => '6001', 'form_id' => '12345',
                    'field_data' => [['name' => 'full_name', 'values' => ['Asha Rao']], ['name' => 'email', 'values' => ['asha@x.test']], ['name' => 'phone_number', 'values' => ['+919800000123']], ['name' => 'city', 'values' => ['Pune']]]]),
                'GET 12345/leads' => Http::response(['data' => [
                    ['id' => 'L1', 'created_time' => '2026-12-17T10:00:00+0000', 'field_data' => [['name' => 'full_name', 'values' => ['Asha Rao']]]],
                    ['id' => 'L2', 'created_time' => '2026-12-17T11:00:00+0000', 'field_data' => [['name' => 'email', 'values' => ['no.phone@x.test']]]],
                ]]),
                default => null,
            };
        };
        $this->getJson('/api/v1/ads/lead-forms?page_id=777', $h)->assertOk()->assertJsonPath('data.0', ['id' => '99999', 'name' => 'Quote form', 'status' => 'active', 'leads_count' => 4, 'created_at' => null, 'tracked' => false, 'webhook' => false]);
        $this->assertSame('Bearer PAGE', collect($this->calls)->firstWhere('path', '777/leadgen_forms')['token'], 'forms are read with the Page token');

        $this->postJson('/api/v1/ads/lead-forms', ['page_id' => '777', 'name' => 'Get a quote', 'questions' => ['FULL_NAME', 'EMAIL', 'PHONE'], 'privacy_url' => 'https://shop.test/privacy'], $h)
            ->assertCreated()->assertJsonPath('data.id', '12345')->assertJsonPath('data.webhook', true);
        $this->assertSame(['name' => 'Get a quote', 'questions' => [['type' => 'FULL_NAME', 'key' => 'full_name'], ['type' => 'EMAIL', 'key' => 'email'], ['type' => 'PHONE', 'key' => 'phone']],
            'privacy_policy' => ['url' => 'https://shop.test/privacy']], $this->posted('777/leadgen_forms')[0]['data']);
        $this->assertSame(['subscribed_fields' => 'messages,feed,leadgen'], $this->posted('777/subscribed_apps')[0]['data'], 'the fields already there are kept');
        $this->postJson('/api/v1/ads/lead-forms', ['page_id' => '777', 'name' => 'x', 'questions' => ['SSN'], 'privacy_url' => 'https://shop.test/p'], $h)->assertStatus(422);

        // The webhook: only the workspace that collects from the form gets the lead.
        $business = $this->business->id;
        [, $other] = $this->createTenant();
        $raw = json_encode(['object' => 'page', 'entry' => [['id' => '777', 'time' => time(), 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => 'L1', 'page_id' => '777', 'form_id' => '12345', 'ad_id' => '6001', 'created_time' => time()]]]]]]);
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->call('POST', '/api/v1/webhooks/meta', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret'), 'CONTENT_TYPE' => 'application/json'], $raw)->assertOk();
        $lead = AdLead::withoutGlobalScopes()->where('leadgen_id', 'L1')->sole();
        $this->assertSame([$business, 'form', 'Asha Rao', 'asha@x.test', '+919800000123', '6001', 'Get a quote'], [$lead->business_id, $lead->source_type, $lead->name, $lead->email, $lead->phone, $lead->source_id, $lead->headline]);
        $contact = Contact::withoutGlobalScopes()->findOrFail($lead->contact_id);
        $this->assertSame(['919800000123', 'meta_lead_form', false, 'asha@x.test'], [$contact->wa_id, $contact->source, (bool) $contact->allow_campaign, $contact->email]);
        $this->assertSame(0, AdLead::withoutGlobalScopes()->where('business_id', $other->id)->count());

        // The regular check: the same lead is kept once, a lead without a phone has no contact.
        $this->artisan('ads:sync-leads')->assertSuccessful();
        $this->assertSame(2, AdLead::withoutGlobalScopes()->where('form_id', '12345')->count());
        $this->assertNull(AdLead::withoutGlobalScopes()->where('leadgen_id', 'L2')->value('contact_id'));
        $this->assertNotNull(MetaLeadForm::withoutGlobalScopes()->where('form_id', '12345')->value('leads_synced_at'));

        $this->app['auth']->forgetGuards();
        $leads = $this->getJson('/api/v1/leads?source_type=form', $h)->assertOk()->json('data');
        $this->assertCount(2, $leads);
        $this->assertSame('Pune', collect(collect($leads)->firstWhere('contact_name', 'Asha Rao')['answers'])->firstWhere('name', 'city')['values'][0]);
        $this->postJson('/api/v1/ads/lead-forms/12345/sync', [], $h)->assertOk()->assertJsonPath('data.new', 0);
    }

    public function test_only_administrators_and_only_their_own_workspace(): void
    {
        $h = $this->authHeaders();
        $this->inTenant(fn () => MetaLeadForm::create(['page_id' => '777', 'form_id' => '12345', 'name' => 'Mine']));
        [$other] = $this->createTenant();
        $this->app['auth']->forgetGuards();
        $theirs = $this->authHeaders();
        $this->postJson('/api/v1/ads/lead-forms/12345/sync', [], $theirs)->assertNotFound();
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic'), $theirs)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.ads.0.media_id'); // the files are not theirs

        $this->createTenant(['broadcast_manager']);
        $this->app['auth']->forgetGuards();
        $bm = $this->authHeaders();
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic'), $bm)->assertForbidden();
        $this->postJson('/api/v1/ads/estimate', [], $bm)->assertForbidden();
        $this->getJson('/api/v1/ads/pixels', $bm)->assertForbidden();
        $this->getJson('/api/v1/ads/permissions', $bm)->assertForbidden();
        $this->getJson('/api/v1/ads/lead-forms?page_id=777', $bm)->assertForbidden();
        $this->postJson('/api/v1/ads/lead-forms', [], $bm)->assertForbidden();
        $this->assertSame([], array_filter($this->calls, fn ($c) => $c['method'] !== 'GET'), 'nothing was sent to Meta');
        $this->assertNotNull($other);
    }
}
