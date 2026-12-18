<?php

namespace Tests\Feature\Growth;

use App\Models\AdLead;
use App\Models\BusinessUser;
use App\Models\ConnectedAccount;
use App\Models\MediaUpload;
use App\Models\MetaAdAccount;
use App\Models\MetaLeadForm;
use App\Models\User;
use App\Services\Ads\MetaLeadFormService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** Ads: interests, cities and regions, saved and custom audiences, placements; lead form checks, full lead sync, new lead notices. */
class AdsTargetingTest extends GrowthTestCase
{
    private array $calls = [];

    /** @var callable */
    private $answer;

    private MetaAdAccount $account;

    private string $media;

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

            return match (true) {
                $path === 'me/accounts' => Http::response(['data' => [
                    ['id' => '777', 'name' => 'My Shop', 'access_token' => 'PAGE', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop']],
                    ['id' => '555', 'name' => 'Other Page', 'access_token' => 'PAGE2'],
                ]]),
                $path === 'act_100/adimages' => Http::response(['images' => ['bytes' => ['hash' => 'HASH']]]),
                $path === '99999' => Http::response(['id' => '99999', 'page' => ['id' => '777', 'name' => 'My Shop']]),
                $path === '44444' => Http::response(['id' => '44444', 'page' => ['id' => '555', 'name' => 'Other Page']]),
                $path === '33333' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400),
                $path === '6001' => Http::response(['id' => '6001', 'name' => 'Shoppers', 'account' => ['id' => 'act_100'], 'targeting' => [
                    'geo_locations' => ['countries' => ['AE']], 'age_min' => 25, 'age_max' => 45, 'publisher_platforms' => ['facebook'], 'facebook_positions' => ['feed'],
                ]]),
                $path === '6002' => Http::response(['id' => '6002', 'name' => 'Not mine', 'account' => ['id' => 'act_999'], 'targeting' => ['geo_locations' => ['countries' => ['US']]]]),
                $r->method() === 'POST' => Http::response(['id' => str_replace('act_100/', 'id-', $path)]),
                default => Http::response(['data' => []]),
            };
        });
        $this->createTenant();
        $this->inTenant(fn () => ConnectedAccount::create(['provider' => 'meta', 'external_id' => '1', 'access_token_encrypted' => 'USER', 'expires_at' => now()->addMonth()]));
        $this->account = $this->inTenant(fn () => MetaAdAccount::create(['external_id' => 'act_100', 'name' => 'Shop', 'currency' => 'INR', 'is_default' => true]));
        Storage::fake('public');
        Storage::disk('public')->put('ads/a', UploadedFile::fake()->image('a.jpg', 600, 600)->getContent());
        $this->media = $this->inTenant(fn () => MediaUpload::create(['disk' => 'public', 'path' => 'ads/a', 'media_type' => 'image', 'original_name' => 'a.jpg', 'size' => 1]))->id;
    }

    private function posted(string $path): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && $c['path'] === $path));
    }

    private function body(string $objective, array $set = [], array $patch = []): array
    {
        return array_replace_recursive([
            'account_id' => $this->account->id, 'name' => 'Summer', 'objective' => $objective, 'page_id' => '777', 'special_ad_category' => null,
            'budget' => ['level' => 'ad_set', 'type' => 'daily', 'bid_strategy' => 'lowest_cost'],
            'ad_sets' => [array_merge(['name' => 'Summer', 'countries' => ['IN'], 'age_min' => 20, 'age_max' => 40, 'budget' => 500,
                'ads' => [['media_id' => $this->media, 'text' => 'New arrivals', 'headline' => 'Hello', 'link' => 'https://shop.test/summer']]], $set)],
        ], $patch);
    }

    // ── Targeting ────────────────────────────────────────────────────────────

    public function test_interests_cities_regions_audiences_and_manual_placements_reach_the_ad_set(): void
    {
        $h = $this->authHeaders();
        $set = [
            'countries' => ['IN', 'AE'],
            'interests' => [['id' => '6003107902433', 'name' => 'Yoga']],
            'locations' => [['key' => '1035921', 'name' => 'Pune', 'type' => 'city', 'country_code' => 'IN', 'radius' => 25], ['key' => '1754', 'name' => 'Goa', 'type' => 'region', 'country_code' => 'IN', 'radius' => 40]],
            'audiences' => [['id' => '23850000000001', 'name' => 'Buyers lookalike']],
            'excluded_audiences' => [['id' => '23850000000002', 'name' => 'Customers']],
            'placements' => ['mode' => 'manual', 'positions' => ['facebook_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status']],
        ];
        $this->postJson('/api/v1/ads/campaigns', $this->body('whatsapp', $set), $h)->assertCreated();
        $t = $this->posted('act_100/adsets')[0]['data']['targeting'];
        // A country that has a chosen city or region in it is left out: Meta refuses overlapping places.
        $this->assertSame(['countries' => ['AE'], 'regions' => [['key' => '1754']], 'cities' => [['key' => '1035921', 'radius' => 25, 'distance_unit' => 'kilometer']]], $t['geo_locations']);
        $this->assertSame([['interests' => [['id' => '6003107902433', 'name' => 'Yoga']]]], $t['flexible_spec']);
        $this->assertSame([['id' => '23850000000001']], $t['custom_audiences']);
        $this->assertSame([['id' => '23850000000002']], $t['excluded_custom_audiences']);
        $this->assertSame(['facebook', 'instagram', 'whatsapp'], $t['publisher_platforms']);
        $this->assertSame([['feed'], ['story', 'reels'], ['status']], [$t['facebook_positions'], $t['instagram_positions'], $t['whatsapp_positions']]);
        $this->assertSame(['advantage_audience' => 0], $t['targeting_automation']);

        // Automatic placements send no placement fields at all (Advantage+ placements).
        $this->calls = [];
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['placements' => ['mode' => 'automatic', 'positions' => []]]), $h)->assertCreated();
        $t = $this->posted('act_100/adsets')[0]['data']['targeting'];
        $this->assertSame(['geo_locations', 'age_min', 'age_max', 'targeting_automation'], array_keys($t));
    }

    public function test_placements_must_fit_the_goal_and_meta_pairing_rules(): void
    {
        $h = $this->authHeaders();
        $cases = [
            ['instagram', ['facebook_feed', 'instagram_feed']],            // Instagram chats run on Instagram only
            ['messenger', ['instagram_story', 'whatsapp_status']],         // not for Messenger chats
            ['traffic', ['whatsapp_status']],                               // Status needs Instagram Stories
            ['traffic', ['facebook_story']],                                // Facebook Stories need Facebook feed or Instagram Stories
            ['traffic', []],                                                // manual needs at least one
            ['traffic', ['tiktok']],
        ];
        foreach ($cases as [$goal, $positions]) {
            $this->postJson('/api/v1/ads/campaigns', $this->body($goal, ['placements' => ['mode' => 'manual', 'positions' => $positions]]), $h)
                ->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.placements');
        }
        // No Status for special ad categories.
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['placements' => ['mode' => 'manual', 'positions' => ['instagram_story', 'whatsapp_status']]], ['special_ad_category' => 'HOUSING']), $h)
            ->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.placements');
        $this->assertSame([], $this->posted('act_100/campaigns'), 'nothing was sent to Meta');

        $this->getJson('/api/v1/ads/placements', $h)->assertOk()
            ->assertJsonPath('data.goals.instagram', ['instagram_feed', 'instagram_story', 'instagram_reels'])
            ->assertJsonPath('data.goals.whatsapp', ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status']);
    }

    public function test_a_saved_audience_replaces_who_and_must_belong_to_the_ad_account(): void
    {
        $h = $this->authHeaders();
        $set = ['countries' => [], 'saved_audience_id' => '6001', 'audiences' => [['id' => '23850000000001']], 'placements' => ['mode' => 'manual', 'positions' => ['instagram_feed']]];
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', $set), $h)->assertCreated();
        $t = $this->posted('act_100/adsets')[0]['data']['targeting'];
        $this->assertSame(['countries' => ['AE']], $t['geo_locations']);
        $this->assertSame([25, 45, [['id' => '23850000000001']], ['instagram'], ['stream']], [$t['age_min'], $t['age_max'], $t['custom_audiences'], $t['publisher_platforms'], $t['instagram_positions']]);
        $this->assertArrayNotHasKey('facebook_positions', $t, "the saved audience's own placements give way to the chosen ones");

        $this->calls = [];
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['saved_audience_id' => '6002']), $h)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.saved_audience_id');
        $this->assertSame([], $this->posted('act_100/campaigns'));

        // Without countries, places or a saved audience there is no one to show the ads to.
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['countries' => []]), $h)->assertStatus(422)->assertJsonValidationErrors('ad_sets.0.countries');
        // Places alone are enough.
        $this->postJson('/api/v1/ads/campaigns', $this->body('traffic', ['countries' => [], 'locations' => [['key' => '1035921', 'name' => 'Pune', 'type' => 'city', 'country_code' => 'IN']]]), $h)->assertCreated();
        $this->assertSame(['cities' => [['key' => '1035921']]], $this->posted('act_100/adsets')[0]['data']['targeting']['geo_locations']);
    }

    public function test_estimate_uses_the_full_targeting(): void
    {
        $h = $this->authHeaders();
        $this->answer = fn ($m, $path) => $path === 'act_100/delivery_estimate' ? Http::response(['data' => [['estimate_mau_lower_bound' => 1000, 'estimate_mau_upper_bound' => 2000]]]) : null;
        $body = ['account_id' => $this->account->id, 'objective' => 'traffic', 'countries' => [], 'age_min' => 18, 'age_max' => 40,
            'interests' => [['id' => '6003107902433', 'name' => 'Yoga']], 'locations' => [['key' => '1035921', 'name' => 'Pune', 'type' => 'city', 'country_code' => 'IN', 'radius' => 30]],
            'audiences' => [['id' => '23850000000001']], 'excluded_audiences' => [['id' => '23850000000002']], 'placements' => ['mode' => 'manual', 'positions' => ['instagram_feed']]];
        $this->postJson('/api/v1/ads/estimate', $body, $h)->assertOk()->assertJsonPath('data.audience', ['lower' => 1000, 'upper' => 2000]);
        $spec = json_decode(collect($this->calls)->firstWhere('path', 'act_100/delivery_estimate')['data']['targeting_spec'], true);
        $this->assertSame([['key' => '1035921', 'radius' => 30, 'distance_unit' => 'kilometer']], $spec['geo_locations']['cities']);
        $this->assertSame([[['id' => '6003107902433', 'name' => 'Yoga']], [['id' => '23850000000001']], [['id' => '23850000000002']], ['instagram'], ['stream']],
            [$spec['flexible_spec'][0]['interests'], $spec['custom_audiences'], $spec['excluded_custom_audiences'], $spec['publisher_platforms'], $spec['instagram_positions']]);

        $this->calls = [];
        $this->postJson('/api/v1/ads/estimate', ['account_id' => $this->account->id, 'objective' => 'traffic', 'saved_audience_id' => '6001', 'age_min' => 18, 'age_max' => 65], $h)->assertOk();
        $spec = json_decode(collect($this->calls)->firstWhere('path', 'act_100/delivery_estimate')['data']['targeting_spec'], true);
        $this->assertSame([['countries' => ['AE']], 25], [$spec['geo_locations'], $spec['age_min']]);
    }

    public function test_searching_interests_and_places_and_listing_audiences(): void
    {
        $h = $this->authHeaders();
        $this->answer = function ($m, $path, $q) {
            if ($path === 'search' && $q['type'] === 'adinterest') {
                return Http::response(['data' => [['id' => '6003107902433', 'name' => 'Yoga', 'audience_size_lower_bound' => 100, 'audience_size_upper_bound' => 200, 'path' => ['Fitness', 'Yoga']]]]);
            }
            if ($path === 'search' && $q['type'] === 'adgeolocation') {
                return Http::response(['data' => [['key' => '1035921', 'name' => 'Pune', 'type' => 'city', 'country_code' => 'IN', 'country_name' => 'India', 'region' => 'Maharashtra']]]);
            }

            return match ($path) {
                'act_100/saved_audiences' => Http::response(['data' => [['id' => '6001', 'name' => 'Shoppers', 'approximate_count_lower_bound' => 5000, 'approximate_count_upper_bound' => 6000]]]),
                'act_100/customaudiences' => Http::response(['data' => [['id' => '23850000000001', 'name' => 'Buyers lookalike', 'subtype' => 'LOOKALIKE'], ['id' => '23850000000002', 'name' => 'Customers', 'subtype' => 'CUSTOM']]]),
                default => null,
            };
        };
        $this->getJson('/api/v1/ads/targeting/search?type=interest&q=yog', $h)->assertOk()
            ->assertJsonPath('data.0', ['id' => '6003107902433', 'name' => 'Yoga', 'audience' => ['lower' => 100, 'upper' => 200], 'path' => ['Fitness', 'Yoga']]);
        $this->getJson('/api/v1/ads/targeting/search?type=location&q=pun', $h)->assertOk()
            ->assertJsonPath('data.0', ['key' => '1035921', 'name' => 'Pune', 'type' => 'city', 'country_code' => 'IN', 'country_name' => 'India', 'region' => 'Maharashtra']);
        $q = collect($this->calls)->where('path', 'search')->last()['data'];
        $this->assertSame(['adgeolocation', ['city', 'region']], [$q['type'], json_decode($q['location_types'], true)]);
        $this->getJson('/api/v1/ads/targeting/search?type=interest&q=', $h)->assertStatus(422);

        $this->getJson('/api/v1/ads/audiences?account_id='.$this->account->id, $h)->assertOk()
            ->assertJsonPath('data.saved.0', ['id' => '6001', 'name' => 'Shoppers', 'size' => ['lower' => 5000, 'upper' => 6000]])
            ->assertJsonPath('data.custom.0.kind', 'lookalike')->assertJsonPath('data.custom.1.kind', 'custom');
    }

    public function test_targeting_is_kept_with_drafts(): void
    {
        $h = $this->authHeaders();
        $data = ['version' => 2, 'objective' => 'traffic', 'ad_sets' => [['name' => 'India', 'interests' => [['id' => '6003107902433', 'name' => 'Yoga']],
            'locations' => [['key' => '1035921', 'name' => 'Pune', 'type' => 'city', 'country_code' => 'IN', 'radius' => '25']], 'saved_audience_id' => '6001',
            'audiences' => [['id' => '23850000000001', 'name' => 'Buyers']], 'excluded_audiences' => [['id' => '23850000000002', 'name' => 'Customers']],
            'placements' => ['mode' => 'manual', 'positions' => ['facebook_feed']]]]];
        $id = $this->postJson('/api/v1/ads/drafts', ['name' => 'T', 'data' => $data], $h)->assertCreated()->json('data.id');
        $res = $this->getJson("/api/v1/ads/drafts/$id", $h)->assertOk();
        $this->assertEquals($data['ad_sets'][0], $res->json('data.data.ad_sets.0'));
        $this->assertSame([], $this->calls);
    }

    public function test_only_administrators_search_and_list_audiences(): void
    {
        $this->createTenant(['broadcast_manager']);
        $bm = $this->authHeaders();
        $this->getJson('/api/v1/ads/targeting/search?type=interest&q=yoga', $bm)->assertForbidden();
        $this->getJson('/api/v1/ads/audiences?account_id='.$this->account->id, $bm)->assertForbidden();
        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/ads/audiences?account_id='.$this->account->id, $this->authHeaders())->assertNotFound(); // another workspace's ad account
        $this->assertSame([], $this->calls);
    }

    // ── Lead ads ─────────────────────────────────────────────────────────────

    public function test_a_lead_campaign_needs_a_form_of_the_chosen_page(): void
    {
        $h = $this->authHeaders();
        $this->postJson('/api/v1/ads/campaigns', $this->body('leads', [], ['lead_form_id' => '44444']), $h)->assertStatus(422)->assertJsonValidationErrors('lead_form_id');
        $this->postJson('/api/v1/ads/campaigns', $this->body('leads', [], ['lead_form_id' => '33333']), $h)->assertStatus(422)->assertJsonValidationErrors('lead_form_id');
        $this->assertSame([], $this->posted('act_100/campaigns'), 'nothing was made at Meta');
        $this->assertSame([], $this->posted('act_100/adimages'));

        $this->postJson('/api/v1/ads/campaigns', $this->body('leads', [], ['lead_form_id' => '99999']), $h)->assertCreated();
        $this->assertSame('Bearer PAGE', collect($this->calls)->firstWhere('path', '99999')['token'], 'the form is read with the Page token');
    }

    /** 1,300 leads, newest first like Meta, 100 a page. */
    private function fakeLeads(int $total, Carbon $newest): void
    {
        $this->answer = function ($m, $path, $q) use ($total, $newest) {
            if ($path !== '12345/leads') {
                return null;
            }
            $after = isset($q['filtering']) ? (int) json_decode($q['filtering'], true)[0]['value'] : 0;
            $all = [];
            for ($i = 0; $i < $total; $i++) {
                $at = $newest->copy()->subMinutes($i);
                if ($at->getTimestamp() > $after) {
                    $all[] = ['id' => 'L'.$i, 'created_time' => $at->toIso8601String(), 'field_data' => [['name' => 'full_name', 'values' => ["Lead $i"]]]];
                }
            }
            $from = isset($q['after']) ? (int) substr($q['after'], 1) : 0;
            $page = array_slice($all, $from, 100);
            $next = $from + 100 < count($all);

            return Http::response(['data' => $page] + ($next ? ['paging' => ['cursors' => ['after' => 'c'.($from + 100)], 'next' => 'https://graph.facebook.com/next']] : []));
        };
    }

    public function test_lead_sync_does_not_lose_leads_past_one_thousand(): void
    {
        $form = $this->inTenant(fn () => MetaLeadForm::create(['page_id' => '777', 'form_id' => '12345', 'name' => 'Quote', 'leads_synced_at' => now()->subDays(3)]));
        $this->fakeLeads(1300, now()->subHour());
        $sync = fn () => $this->inTenant(fn () => app(MetaLeadFormService::class)->sync($form->fresh()));

        $this->assertSame(1000, $sync());
        $this->assertSame(300, $sync(), 'the next run goes on where the first stopped');
        $this->assertSame(1300, $this->inTenant(fn () => AdLead::where('form_id', '12345')->count()));
        $fresh = $form->fresh();
        $this->assertNull($fresh->leads_cursor);
        $this->assertTrue($fresh->leads_synced_at->greaterThan(now()->subMinute()));
        $this->assertSame(0, $sync());
    }

    public function test_new_form_leads_tell_the_people_who_handle_leads(): void
    {
        $owner = $this->user;
        $contactManager = User::create(['name' => 'CM', 'email' => 'cm@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $contactManager->id, 'roles' => ['contact_manager'], 'accepted_at' => now()]);
        $designer = User::create(['name' => 'TM', 'email' => 'tm@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $designer->id, 'roles' => ['template_manager'], 'accepted_at' => now()]);
        $form = $this->inTenant(fn () => MetaLeadForm::create(['page_id' => '777', 'form_id' => '12345', 'name' => 'Quote', 'leads_synced_at' => now()->subDay(), 'created_at' => now()->subDays(2)]));

        // By the webhook: one notice per lead.
        $this->answer = fn ($m, $path) => $path === 'L9' ? Http::response(['id' => 'L9', 'created_time' => now()->toIso8601String(), 'field_data' => [['name' => 'full_name', 'values' => ['Asha Rao']]]]) : null;
        $this->inTenant(fn () => app(MetaLeadFormService::class)->fetch($form, 'L9'));
        $this->inTenant(fn () => app(MetaLeadFormService::class)->fetch($form, 'L9')); // the same lead again: no second notice
        $notices = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'notify'));
        $this->assertCount(1, $notices);
        [, $business, $to, $type, $title] = $notices[0];
        $this->assertSame([$this->business->id, 'system', 'New lead from Quote'], [$business, $type, $title]);
        sort($to);
        $expected = [$owner->id, $contactManager->id];
        sort($expected);
        $this->assertSame($expected, $to);

        // By the regular check: one notice for the lot.
        self::$sent = [];
        $this->fakeLeads(3, now()->subMinutes(5));
        $this->inTenant(fn () => app(MetaLeadFormService::class)->sync($form->fresh()));
        $notices = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'notify'));
        $this->assertCount(1, $notices);
        $this->assertSame('3 new leads from Quote', $notices[0][4]);

        // Leads older than the form here (the first fetch of a form already in use) are brought in quietly.
        self::$sent = [];
        $old = $this->inTenant(fn () => MetaLeadForm::create(['page_id' => '777', 'form_id' => '12346', 'name' => 'Old']));
        $this->answer = fn ($m, $path) => $path === '12346/leads' ? Http::response(['data' => [['id' => 'OLD1', 'created_time' => now()->subYear()->toIso8601String(), 'field_data' => []]]]) : null;
        $this->assertSame(1, $this->inTenant(fn () => app(MetaLeadFormService::class)->sync($old)));
        $this->assertSame([], array_filter(self::$sent, fn ($s) => $s[0] === 'notify'));
    }
}
