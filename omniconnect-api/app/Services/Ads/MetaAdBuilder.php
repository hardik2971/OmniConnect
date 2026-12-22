<?php

namespace App\Services\Ads;

use App\Exceptions\WhatsAppException;
use App\Models\MetaAdAccount;
use App\Services\Connectors\MetaPagesService;
use App\Services\Connectors\OAuthAccountService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Makes a whole Meta campaign: the campaign, its ad sets and their ads, for one of several goals. Everything is created
 * switched off. When Meta refuses any part, the half-made campaign is removed again and the part is named.
 *
 * Goals map to Meta's outcome objectives (Marketing API reference: ad-campaign-group, ad-campaign; lead ads guide;
 * click-to-Messenger and click-to-Instagram guides). See the notes of this feature for the doc links.
 */
class MetaAdBuilder
{
    /** objective, optimization_goal, destination_type, promoted_object kind, the fixed link and the buttons allowed. */
    public const GOALS = [
        'whatsapp' => ['objective' => 'OUTCOME_ENGAGEMENT', 'optimization_goal' => 'CONVERSATIONS', 'destination_type' => 'WHATSAPP', 'promote' => 'page',
            'link' => 'https://api.whatsapp.com/send', 'app_destination' => 'WHATSAPP', 'ctas' => ['WHATSAPP_MESSAGE']],
        'messenger' => ['objective' => 'OUTCOME_ENGAGEMENT', 'optimization_goal' => 'CONVERSATIONS', 'destination_type' => 'MESSENGER', 'promote' => 'page',
            'link' => 'https://fb.com/messenger_doc/', 'app_destination' => 'MESSENGER', 'ctas' => ['MESSAGE_PAGE']],
        'instagram' => ['objective' => 'OUTCOME_ENGAGEMENT', 'optimization_goal' => 'CONVERSATIONS', 'destination_type' => 'INSTAGRAM_DIRECT', 'promote' => 'page',
            'link' => 'https://www.instagram.com/', 'app_destination' => 'INSTAGRAM_DIRECT', 'ctas' => ['INSTAGRAM_MESSAGE']],
        'traffic' => ['objective' => 'OUTCOME_TRAFFIC', 'optimization_goal' => 'LINK_CLICKS', 'destination_type' => 'WEBSITE', 'promote' => null,
            'link' => null, 'ctas' => ['LEARN_MORE', 'SHOP_NOW', 'SIGN_UP', 'BOOK_NOW', 'CONTACT_US', 'GET_OFFER', 'ORDER_NOW', 'SUBSCRIBE', 'DOWNLOAD']],
        // Instant Form: "link can only be https://fb.me/".
        'leads' => ['objective' => 'OUTCOME_LEADS', 'optimization_goal' => 'LEAD_GENERATION', 'destination_type' => 'ON_AD', 'promote' => 'page',
            'link' => 'https://fb.me/', 'ctas' => ['SIGN_UP', 'APPLY_NOW', 'GET_QUOTE', 'LEARN_MORE', 'SUBSCRIBE', 'DOWNLOAD']],
        'sales' => ['objective' => 'OUTCOME_SALES', 'optimization_goal' => 'OFFSITE_CONVERSIONS', 'destination_type' => 'WEBSITE', 'promote' => 'pixel',
            'link' => null, 'ctas' => ['SHOP_NOW', 'BUY_NOW', 'ORDER_NOW', 'GET_OFFER', 'LEARN_MORE', 'SIGN_UP', 'BOOK_NOW']],
        'awareness' => ['objective' => 'OUTCOME_AWARENESS', 'optimization_goal' => 'REACH', 'destination_type' => null, 'promote' => null,
            'link' => null, 'ctas' => ['LEARN_MORE', 'SHOP_NOW', 'CONTACT_US', 'SIGN_UP', 'BOOK_NOW']],
    ];

    /** Website actions a sales campaign can be optimised for. */
    public const CONVERSION_EVENTS = ['PURCHASE', 'ADD_TO_CART', 'INITIATED_CHECKOUT', 'LEAD', 'COMPLETE_REGISTRATION', 'CONTENT_VIEW'];

    /** Permissions each goal needs on top of ads_management / ads_read / pages_show_list. */
    public const PERMISSIONS = [
        'base' => ['ads_management', 'ads_read', 'pages_show_list', 'pages_read_engagement'],
        'instagram' => ['instagram_basic'],
        'leads' => ['pages_manage_ads', 'leads_retrieval', 'pages_manage_metadata'],
    ];

    /** Where ads can show (manual placements): Meta's platform, the targeting field of its positions, and the position. */
    public const PLACEMENTS = [
        'facebook_feed' => ['facebook', 'facebook_positions', 'feed'],
        'facebook_story' => ['facebook', 'facebook_positions', 'story'],
        'facebook_reels' => ['facebook', 'facebook_positions', 'facebook_reels'],
        'instagram_feed' => ['instagram', 'instagram_positions', 'stream'],
        'instagram_story' => ['instagram', 'instagram_positions', 'story'],
        'instagram_reels' => ['instagram', 'instagram_positions', 'reels'],
        // Ads in WhatsApp Status: only together with Instagram Stories, never for special ad categories.
        'whatsapp_status' => ['whatsapp', 'whatsapp_positions', 'status'],
    ];

    /**
     * The placements each goal can choose by hand. Click to Instagram runs on Instagram only; WhatsApp Status is offered
     * where Meta lists the objective and destination for it. Messenger has no placement left to choose: Meta removed
     * Messenger Stories (v26) and the inbox is no longer in the placement reference.
     */
    public const GOAL_PLACEMENTS = [
        'whatsapp' => ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status'],
        'messenger' => ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels'],
        'instagram' => ['instagram_feed', 'instagram_story', 'instagram_reels'],
        'traffic' => ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status'],
        'leads' => ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status'],
        'sales' => ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status'],
        'awareness' => ['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status'],
    ];

    /** Placement fields of a targeting spec: a saved audience's own give way to the ones chosen here. */
    private const PLACEMENT_FIELDS = ['publisher_platforms', 'facebook_positions', 'instagram_positions', 'messenger_positions', 'audience_network_positions',
        'whatsapp_positions', 'threads_positions', 'device_platforms'];

    public function __construct(private OAuthAccountService $accounts, private WhatsAppCloudService $graph, private MetaPagesService $pages) {}

    /**
     * @param  array  $s  name, objective, page_id, special_ad_category, budget{level, type, amount, bid_strategy, bid_amount}, starts_at, ends_at,
     *                    pixel_id, conversion_event, lead_form_id,
     *                    ad_sets[]{name, countries[], age_min, age_max, gender, budget, ads[]{name, media{key, type, name, read}, cover?, text, headline, description, cta, link, url_tags}}
     * @return array{campaign_id: string, ad_sets: list<array{id: string, ads: list<string>}>}
     */
    public function build(MetaAdAccount $a, array $s): array
    {
        $goal = self::GOALS[$s['objective']];
        $act = $a->external_id;
        $page = $this->pages->find($s['page_id']);
        $budget = $s['budget'];
        $cbo = $budget['level'] === 'campaign';
        $bid = ($budget['bid_strategy'] ?? 'lowest_cost') === 'cost_cap' ? 'COST_CAP' : 'LOWEST_COST_WITHOUT_CAP';
        $ig = $page['instagram']['id'] ?? null;
        if ($s['objective'] === 'instagram' && ! $ig) {
            throw new AdBuildException(new WhatsAppException('This Page has no Instagram professional account linked to it.', null, 422), ['path' => 'page_id', 'object' => 'campaign', 'name' => $s['name'], 'message' => 'No Instagram account'], false);
        }

        // Saved audiences are read (and checked to be this account's) before anything is made.
        $saved = $this->savedAudiences($a, array_map(fn ($set) => $set['saved_audience_id'] ?? null, $s['ad_sets']), 'ad_sets.%d.saved_audience_id');

        // Pictures and videos first: nothing exists in the account yet when one is refused.
        $uploaded = [];
        foreach ($s['ad_sets'] as $i => $set) {
            foreach ($set['ads'] as $j => $ad) {
                foreach (array_filter([$ad['media'], $ad['cover'] ?? null]) as $m) {
                    if (! isset($uploaded[$m['key']])) {
                        try {
                            $uploaded[$m['key']] = $this->upload($act, $m);
                        } catch (WhatsAppException $e) {
                            throw new AdBuildException($e, ['path' => "ad_sets.$i.ads.$j.media", 'object' => 'media', 'name' => $ad['name'], 'message' => $e->getMessage()], false);
                        }
                    }
                }
            }
        }

        try {
            $campaign = (string) $this->call('POST', $act.'/campaigns', [
                'name' => $s['name'], 'objective' => $goal['objective'], 'status' => 'PAUSED',
                // Required since v24 when the budget is on the ad sets.
                'is_adset_budget_sharing_enabled' => $cbo ? null : false,
                'daily_budget' => $cbo && $budget['type'] === 'daily' ? $a->toMinor((float) $budget['amount']) : null,
                'lifetime_budget' => $cbo && $budget['type'] === 'lifetime' ? $a->toMinor((float) $budget['amount']) : null,
                'bid_strategy' => $cbo ? $bid : null,
                'special_ad_categories' => empty($s['special_ad_category']) ? [] : [$s['special_ad_category']],
                'special_ad_category_country' => empty($s['special_ad_category']) ? null : ($this->countries($s) ?: null),
            ])['id'];
        } catch (WhatsAppException $e) {
            throw new AdBuildException($e, ['path' => 'campaign', 'object' => 'campaign', 'name' => $s['name'], 'message' => $e->getMessage()], false);
        }

        $made = [];
        $path = 'campaign';
        $object = ['campaign', $s['name']];
        try {
            foreach ($s['ad_sets'] as $i => $set) {
                [$path, $object] = ["ad_sets.$i", ['ad_set', $set['name']]];
                $setId = (string) $this->call('POST', $act.'/adsets', $this->adSet($a, $s, $set, $campaign, $page, $goal, $cbo, $bid, $saved[$i] ?? null))['id'];
                $made[$i] = ['id' => $setId, 'ads' => []];
                foreach ($set['ads'] as $j => $ad) {
                    [$path, $object] = ["ad_sets.$i.ads.$j", ['ad', $ad['name']]];
                    $creative = $this->call('POST', $act.'/adcreatives', array_filter([
                        'name' => $ad['name'], 'object_story_spec' => $this->story($s, $ad, $page, $goal, $ig, $uploaded),
                        'url_tags' => empty($ad['url_tags']) ? null : ltrim($ad['url_tags'], '?&'),
                    ], fn ($v) => $v !== null))['id'];
                    $made[$i]['ads'][] = (string) $this->call('POST', $act.'/ads', ['name' => $ad['name'], 'adset_id' => $setId, 'creative' => ['creative_id' => $creative], 'status' => 'PAUSED'])['id'];
                }
            }
        } catch (WhatsAppException $e) {
            $removed = (bool) rescue(fn () => $this->call('DELETE', $campaign) || true, function () use ($campaign) {
                Log::warning('[ads] half-made campaign not removed', ['campaign' => $campaign]);

                return false;
            }, false);
            throw new AdBuildException($e, ['path' => $path, 'object' => $object[0], 'name' => $object[1], 'message' => $e->getMessage()], $removed, $removed ? null : $campaign);
        }

        return ['campaign_id' => $campaign, 'ad_sets' => array_values($made)];
    }

    /** Pixels (datasets) of the ad account, for sales campaigns. */
    public function pixels(MetaAdAccount $a): array
    {
        return array_map(fn ($p) => ['id' => (string) $p['id'], 'name' => $p['name'] ?? (string) $p['id']],
            $this->call('GET', $a->external_id.'/adspixels', ['fields' => 'id,name', 'limit' => 100])['data'] ?? []);
    }

    /**
     * Meta's estimate of the audience and of daily results at a daily amount, or available false when Meta gives none.
     *
     * @param  array  $s  objective, page_id, pixel_id, conversion_event, countries, age_min, age_max, gender, daily_budget
     */
    public function estimate(MetaAdAccount $a, array $s): array
    {
        $goal = self::GOALS[$s['objective']];
        $saved = $this->savedAudiences($a, [$s['saved_audience_id'] ?? null], 'saved_audience_id')[0] ?? null;
        try {
            $promoted = match ($goal['promote']) {
                'page' => ['page_id' => $s['page_id']],
                'pixel' => empty($s['pixel_id']) ? null : ['pixel_id' => $s['pixel_id'], 'custom_event_type' => $s['conversion_event'] ?? 'PURCHASE'],
                default => null,
            };
            $res = $this->call('GET', $a->external_id.'/delivery_estimate', array_filter([
                'targeting_spec' => json_encode($this->targeting($s, $saved)), 'optimization_goal' => $goal['optimization_goal'],
                'promoted_object' => $promoted ? json_encode($promoted) : null,
            ]));
        } catch (WhatsAppException $e) {
            if ($e->metaCode === 190) {
                throw $e;
            }

            return ['available' => false, 'reason' => $e->getMessage()];
        }
        $row = $res['data'][0] ?? null;
        if (! $row || ($row['estimate_ready'] ?? true) === false) {
            return ['available' => false, 'reason' => null];
        }
        $lower = $row['estimate_mau_lower_bound'] ?? $row['estimate_mau'] ?? null;
        $upper = $row['estimate_mau_upper_bound'] ?? $row['estimate_mau'] ?? null;
        $daily = $this->atSpend($row['daily_outcomes_curve'] ?? [], $a->toMinor((float) ($s['daily_budget'] ?? 0)));

        return ['available' => $lower !== null || $daily !== null, 'reason' => null,
            'audience' => $lower !== null ? ['lower' => (int) $lower, 'upper' => (int) $upper] : null,
            'daily' => $daily ? ['reach' => (int) round($daily['reach'] ?? 0), 'impressions' => (int) round($daily['impressions'] ?? 0), 'results' => (int) round($daily['actions'] ?? 0)] : null,
        ];
    }

    /** The point of Meta's daily curve at $spend (minor units), straight between the two nearest points. */
    private function atSpend(array $curve, int $spend): ?array
    {
        $curve = array_values(array_filter($curve, fn ($p) => isset($p['spend'])));
        if (! $curve || $spend <= 0) {
            return null;
        }
        usort($curve, fn ($x, $y) => $x['spend'] <=> $y['spend']);
        $prev = ['spend' => 0, 'reach' => 0, 'impressions' => 0, 'actions' => 0];
        foreach ($curve as $p) {
            if ($p['spend'] >= $spend) {
                $f = $p['spend'] == $prev['spend'] ? 1 : ($spend - $prev['spend']) / ($p['spend'] - $prev['spend']);

                return array_map(fn ($k) => ($prev[$k] ?? 0) + (($p[$k] ?? 0) - ($prev[$k] ?? 0)) * $f, ['reach' => 'reach', 'impressions' => 'impressions', 'actions' => 'actions']);
            }
            $prev = $p;
        }

        return ['reach' => $prev['reach'] ?? 0, 'impressions' => $prev['impressions'] ?? 0, 'actions' => $prev['actions'] ?? 0];
    }

    private function adSet(MetaAdAccount $a, array $s, array $set, string $campaign, array $page, array $goal, bool $cbo, string $bid, ?array $saved = null): array
    {
        $budget = $s['budget'];
        $amount = $cbo ? null : $a->toMinor((float) $set['budget']);

        return [
            'name' => $set['name'], 'campaign_id' => $campaign, 'status' => 'PAUSED',
            'daily_budget' => ! $cbo && $budget['type'] === 'daily' ? $amount : null,
            'lifetime_budget' => ! $cbo && $budget['type'] === 'lifetime' ? $amount : null,
            'billing_event' => 'IMPRESSIONS', 'optimization_goal' => $goal['optimization_goal'],
            'bid_strategy' => $cbo ? null : $bid,
            'bid_amount' => $bid === 'COST_CAP' ? $a->toMinor((float) $budget['bid_amount']) : null,
            'destination_type' => $goal['destination_type'],
            'promoted_object' => match ($goal['promote']) {
                'page' => ['page_id' => $page['id']],
                'pixel' => ['pixel_id' => $s['pixel_id'], 'custom_event_type' => $s['conversion_event'] ?? 'PURCHASE'],
                default => null,
            },
            'start_time' => $s['starts_at'] ?? null, 'end_time' => $s['ends_at'] ?? null,
            'targeting' => $this->targeting($set, $saved),
        ];
    }

    /**
     * Who sees the ads and where. With a saved audience its own targeting is used for who (places, ages, interests…);
     * the custom audiences and the placements chosen here are added either way. Automatic placements send no placement
     * fields at all, which is Advantage+ placements.
     *
     * @param  array  $t  countries, age_min, age_max, gender, interests[]{id,name}, locations[]{key,type,country_code,radius},
     *                    audiences[]{id}, excluded_audiences[]{id}, placements{mode, positions[]}
     */
    private function targeting(array $t, ?array $saved = null): array
    {
        if ($saved !== null) {
            $spec = array_diff_key($saved, array_flip(self::PLACEMENT_FIELDS));
        } else {
            $places = collect($t['locations'] ?? []);
            // A country with a chosen city or region in it is left out: Meta refuses places that overlap.
            $covered = $places->pluck('country_code')->filter()->all();
            $geo = array_filter([
                'countries' => array_values(array_diff($t['countries'] ?? [], $covered)),
                'regions' => $places->where('type', 'region')->map(fn ($l) => ['key' => (string) $l['key']])->values()->all(),
                'cities' => $places->where('type', 'city')->map(fn ($l) => ['key' => (string) $l['key']]
                    + (isset($l['radius']) ? ['radius' => (int) $l['radius'], 'distance_unit' => 'kilometer'] : []))->values()->all(),
            ]);
            $spec = array_filter([
                'geo_locations' => $geo, 'age_min' => (int) $t['age_min'], 'age_max' => (int) $t['age_max'],
                'genders' => ['men' => [1], 'women' => [2]][$t['gender'] ?? ''] ?? null, 'targeting_automation' => ['advantage_audience' => 0],
            ], fn ($v) => $v !== null);
            if (! empty($t['interests'])) {
                $spec['flexible_spec'] = [['interests' => array_map(fn ($i) => ['id' => (string) $i['id'], 'name' => (string) ($i['name'] ?? '')], array_values($t['interests']))]];
            }
        }
        foreach (['audiences' => 'custom_audiences', 'excluded_audiences' => 'excluded_custom_audiences'] as $ours => $field) {
            $ids = array_map(fn ($x) => ['id' => (string) $x['id']], array_values($t[$ours] ?? []));
            if ($ids) {
                $spec[$field] = array_values(array_merge($spec[$field] ?? [], $ids));
            }
        }
        if (($t['placements']['mode'] ?? 'automatic') === 'manual') {
            $chosen = array_intersect_key(self::PLACEMENTS, array_flip($t['placements']['positions'] ?? []));
            $spec['publisher_platforms'] = array_values(array_unique(array_column($chosen, 0)));
            foreach ($chosen as [, $field, $position]) {
                $spec[$field][] = $position;
            }
        }

        return $spec;
    }

    /** The placements a goal can choose by hand; WhatsApp Status never with a special ad category. */
    public static function placementsFor(string $objective, ?string $special = null): array
    {
        $list = self::GOAL_PLACEMENTS[$objective] ?? [];

        return $special ? array_values(array_diff($list, ['whatsapp_status'])) : $list;
    }

    /** Why these hand-picked placements can't be used, or null when they can. */
    public static function placementProblem(string $objective, ?string $special, array $positions): ?string
    {
        if (! $positions) {
            return 'Choose at least one placement, or let Meta place the ads.';
        }
        if ($wrong = array_diff($positions, self::placementsFor($objective, $special))) {
            return in_array('whatsapp_status', $wrong, true) && in_array('whatsapp_status', self::GOAL_PLACEMENTS[$objective] ?? [], true)
                ? 'WhatsApp Status is not available for campaigns in a special ad category.'
                : 'Some of these placements are not available for this goal.';
        }
        if (in_array('whatsapp_status', $positions, true) && ! in_array('instagram_story', $positions, true)) {
            return 'WhatsApp Status runs only together with Instagram Stories.';
        }
        if (in_array('facebook_story', $positions, true) && ! array_intersect(['facebook_feed', 'instagram_story'], $positions)) {
            return 'Facebook Stories need Facebook feed or Instagram Stories as well.';
        }

        return null;
    }

    /**
     * The targeting of each saved audience asked for, by position, after checking it is one of this ad account's.
     *
     * @param  list<string|null>  $ids
     * @return array<int, array>
     */
    private function savedAudiences(MetaAdAccount $a, array $ids, string $path): array
    {
        $read = [];
        $out = [];
        foreach ($ids as $i => $id) {
            if (! $id) {
                continue;
            }
            if (! array_key_exists($id, $read)) {
                try {
                    $row = $this->call('GET', $id, ['fields' => 'id,name,account,targeting']);
                    $bare = fn ($v) => preg_replace('/^act_/', '', (string) $v);
                    $mine = $bare($row['account']['id'] ?? $row['account_id'] ?? '') === $bare($a->external_id);
                    $read[$id] = $mine && is_array($row['targeting'] ?? null) ? $row['targeting'] : null;
                } catch (WhatsAppException $e) {
                    if ($e->metaCode === 190) {
                        throw $e;
                    }
                    $read[$id] = null;
                }
            }
            if ($read[$id] === null) {
                throw ValidationException::withMessages([sprintf($path, $i) => 'This saved audience is not in the chosen ad account.']);
            }
            $out[$i] = $read[$id];
        }

        return $out;
    }

    /** Interests or places (cities and regions) matching what was typed, from Meta's targeting search. */
    public function search(string $type, string $q): array
    {
        if ($type === 'interest') {
            $rows = $this->call('GET', 'search', ['type' => 'adinterest', 'q' => $q, 'limit' => 25])['data'] ?? [];

            return array_map(fn ($r) => ['id' => (string) $r['id'], 'name' => (string) ($r['name'] ?? $r['id']),
                'audience' => isset($r['audience_size_lower_bound']) ? ['lower' => (int) $r['audience_size_lower_bound'], 'upper' => (int) ($r['audience_size_upper_bound'] ?? $r['audience_size_lower_bound'])] : null,
                'path' => array_values(array_map('strval', (array) ($r['path'] ?? [])))], $rows);
        }
        $rows = $this->call('GET', 'search', ['type' => 'adgeolocation', 'q' => $q, 'location_types' => json_encode(['city', 'region']), 'limit' => 25])['data'] ?? [];

        return array_values(array_map(fn ($r) => ['key' => (string) $r['key'], 'name' => (string) ($r['name'] ?? $r['key']), 'type' => $r['type'],
            'country_code' => $r['country_code'] ?? null, 'country_name' => $r['country_name'] ?? null, 'region' => $r['region'] ?? null],
            array_filter($rows, fn ($r) => isset($r['key']) && in_array($r['type'] ?? '', ['city', 'region'], true))));
    }

    /** Saved audiences and custom (and lookalike) audiences of the ad account. */
    public function audiences(MetaAdAccount $a): array
    {
        $size = fn ($r) => isset($r['approximate_count_lower_bound']) ? ['lower' => (int) $r['approximate_count_lower_bound'], 'upper' => (int) ($r['approximate_count_upper_bound'] ?? $r['approximate_count_lower_bound'])] : null;
        $saved = $this->call('GET', $a->external_id.'/saved_audiences', ['fields' => 'id,name,approximate_count_lower_bound,approximate_count_upper_bound', 'limit' => 100])['data'] ?? [];
        $custom = $this->call('GET', $a->external_id.'/customaudiences', ['fields' => 'id,name,subtype,approximate_count_lower_bound,approximate_count_upper_bound', 'limit' => 200])['data'] ?? [];

        return [
            'saved' => array_map(fn ($r) => ['id' => (string) $r['id'], 'name' => (string) ($r['name'] ?? $r['id']), 'size' => $size($r)], $saved),
            'custom' => array_map(fn ($r) => ['id' => (string) $r['id'], 'name' => (string) ($r['name'] ?? $r['id']),
                'kind' => strtoupper((string) ($r['subtype'] ?? '')) === 'LOOKALIKE' ? 'lookalike' : 'custom', 'size' => $size($r)], $custom),
        ];
    }

    /** What the ad shows: a picture or a video with text, headline and a button. */
    private function story(array $s, array $ad, array $page, array $goal, ?string $ig, array $uploaded): array
    {
        $link = $goal['link'] ?? null;
        if ($s['objective'] === 'instagram' && ! empty($page['instagram']['username'])) {
            $link = 'https://www.instagram.com/'.$page['instagram']['username'];
        }
        $link ??= $ad['link'] ?? null ?: 'https://www.facebook.com/'.$page['id'];
        $cta = $ad['cta'] ?? $goal['ctas'][0];
        $value = match (true) {
            isset($goal['app_destination']) => ['app_destination' => $goal['app_destination']],
            $s['objective'] === 'leads' => ['lead_gen_form_id' => $s['lead_form_id']],
            default => ['link' => $link],
        };
        $media = $uploaded[$ad['media']['key']];
        if ($media['type'] === 'video') {
            $thumb = isset($ad['cover']) ? ['image_hash' => $uploaded[$ad['cover']['key']]['hash']] : ['image_url' => $this->thumbnail($media['id'])];
            $body = ['video_data' => array_filter([
                'video_id' => $media['id'], 'message' => $ad['text'], 'title' => $ad['headline'], 'link_description' => $ad['description'] ?? null,
            ] + $thumb + ['call_to_action' => ['type' => $cta, 'value' => $value + ['link' => $link]]], fn ($v) => $v !== null && $v !== '')];
        } else {
            $body = ['link_data' => array_filter([
                'link' => $link, 'message' => $ad['text'], 'name' => $ad['headline'], 'description' => $ad['description'] ?? null,
                'image_hash' => $media['hash'], 'call_to_action' => ['type' => $cta, 'value' => $value],
            ], fn ($v) => $v !== null && $v !== '')];
        }
        // The Instagram account shows the ad on Instagram as itself. Click to WhatsApp ads never sent it, and stay as they were.
        $asInstagram = $s['objective'] !== 'whatsapp' && $ig ? ['instagram_user_id' => $ig] : [];

        return ['page_id' => $page['id']] + $asInstagram + $body;
    }

    /** A picture becomes an image hash, a video a video id. */
    private function upload(string $act, array $m): array
    {
        if ($m['type'] === 'image') {
            $image = $this->call('POST', $act.'/adimages', ['bytes' => base64_encode(($m['read'])())]);

            return ['type' => 'image', 'hash' => collect($image['images'] ?? [])->first()['hash'] ?? throw new WhatsAppException('Facebook did not accept the picture.', null, 422)];
        }
        $token = $this->accounts->token($this->accounts->accountOrFail(OAuthAccountService::META));
        try {
            $res = Http::withToken($token)->acceptJson()->timeout(300)->attach('source', ($m['read'])(), $m['name'] ?: 'video.mp4')
                ->post($this->url($act.'/advideos'), ['name' => $m['name'] ?: 'Ad video']);
        } catch (ConnectionException) {
            throw new WhatsAppException('Could not reach Facebook. Please try again.', null, 502);
        }
        if ($res->failed() || empty($res->json('id'))) {
            throw WhatsAppException::fromResponse($res->json() ?? [], $res->status(), 'Facebook did not accept the video.');
        }

        return ['type' => 'video', 'id' => (string) $res->json('id')];
    }

    /** Meta makes pictures of a new video after a little while. */
    private function thumbnail(string $videoId): string
    {
        $thumbs = collect($this->call('GET', $videoId.'/thumbnails', [])['data'] ?? []);
        $uri = ($thumbs->firstWhere('is_preferred', true) ?? $thumbs->first())['uri'] ?? null;

        return $uri ?: throw new WhatsAppException('Meta is still preparing the video. Add a cover picture, or try again in a minute.', null, 422);
    }

    /** Every country the ad sets reach, with those of chosen cities and regions. */
    private function countries(array $s): array
    {
        return array_values(array_unique(array_filter(array_merge(...array_map(fn ($set) => array_merge($set['countries'] ?? [],
            array_column($set['locations'] ?? [], 'country_code')), $s['ad_sets'])))));
    }

    private function url(string $path): string
    {
        return config('services.meta.graph_url').'/'.config('services.meta.ads_version').'/'.$path;
    }

    private function call(string $method, string $path, array $data = []): array
    {
        $token = $this->accounts->token($this->accounts->accountOrFail(OAuthAccountService::META));

        return $this->graph->graphWithToken($token, $method, $this->url($path), array_filter($data, fn ($v) => $v !== null), 'Facebook did not accept the request.');
    }
}
