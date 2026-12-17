<?php

namespace App\Services\Ads;

use App\Exceptions\WhatsAppException;
use App\Models\AdLead;
use App\Models\MetaAdAccount;
use App\Models\Order;
use App\Services\Connectors\MetaPagesService;
use App\Services\Connectors\OAuthAccountService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Meta ads that start WhatsApp chats: see results, switch on and off, and make a new one (always switched off at first). */
class MetaAdsService
{
    private const CACHE_SECONDS = 300;

    private const INSIGHTS = 'spend,impressions,reach,inline_link_clicks,ctr,cpc,actions';

    /** A chat counts once the person sent a first message. */
    private const CHAT_ACTIONS = ['onsite_conversion.messaging_conversation_started_7d', 'onsite_conversion.messaging_first_reply'];

    public function __construct(private OAuthAccountService $accounts, private WhatsAppCloudService $graph, private MetaPagesService $pages) {}

    // ── Accounts ─────────────────────────────────────────────────────────────

    /** Ad accounts the signed-in person can open. */
    public function available(): array
    {
        $linked = MetaAdAccount::pluck('external_id')->all();

        return array_map(fn ($a) => ['external_id' => $a['id'], 'name' => $a['name'] ?? $a['id'], 'business_name' => $a['business']['name'] ?? null, 'currency' => $a['currency'] ?? null,
            'linked' => in_array($a['id'], $linked, true)],
            $this->call('GET', 'me/adaccounts', ['fields' => 'id,name,currency,business{name}', 'limit' => 200])['data'] ?? []);
    }

    public function link(string $externalId, string $userId): MetaAdAccount
    {
        $a = $this->call('GET', $externalId, ['fields' => 'id,name,currency,timezone_name,business{name}']);

        return MetaAdAccount::updateOrCreate(['external_id' => $a['id']], [
            'name' => $a['name'] ?? $a['id'], 'business_name' => $a['business']['name'] ?? null, 'currency' => $a['currency'] ?? 'USD', 'timezone' => $a['timezone_name'] ?? null,
            'created_by' => $userId, 'is_default' => ! MetaAdAccount::where('is_default', true)->where('external_id', '!=', $a['id'])->exists(),
        ]);
    }

    public function unlink(MetaAdAccount $a): void
    {
        $a->delete();
        if ($a->is_default) {
            MetaAdAccount::query()->oldest()->first()?->update(['is_default' => true]);
        }
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    /** Campaigns with their figures for the last $days days. */
    public function campaigns(MetaAdAccount $a, int $days, bool $fresh = false): array
    {
        return $this->cached($a, "campaigns:$days", $fresh, function () use ($a, $days) {
            $range = $this->range($a, $days);
            $rows = $this->all($a->external_id.'/campaigns', ['fields' => 'id,name,status,effective_status,objective,daily_budget,lifetime_budget,created_time,adsets.limit(50){daily_budget,lifetime_budget}', 'limit' => 100]);
            $figures = collect($this->all($a->external_id.'/insights', ['level' => 'campaign', 'fields' => 'campaign_id,'.self::INSIGHTS, 'time_range' => json_encode($range), 'limit' => 200]))->keyBy('campaign_id');

            return array_map(function ($c) use ($a, $figures) {
                $sets = collect($c['adsets']['data'] ?? []);

                return $this->object($a, $c) + [
                    'objective' => $c['objective'] ?? null, 'ad_sets' => $sets->count(),
                    // The budget is set on the campaign or on its ad sets.
                    'daily_budget' => $a->fromMinor($c['daily_budget'] ?? 0) ?? $a->fromMinor($sets->sum('daily_budget')),
                    'lifetime_budget' => $a->fromMinor($c['lifetime_budget'] ?? 0) ?? $a->fromMinor($sets->sum('lifetime_budget')),
                    'created_at' => $c['created_time'] ?? null, 'figures' => $this->figures($figures[$c['id']] ?? []),
                ];
            }, $rows);
        });
    }

    /** One campaign with its ad sets and ads. */
    public function campaign(string $id, int $days): array
    {
        [$a, $c] = $this->owned($id, 'name,status,effective_status,objective,buying_type,bid_strategy,daily_budget,lifetime_budget,special_ad_categories,created_time');
        $range = json_encode($this->range($a, $days));
        $sets = $this->all($id.'/adsets', ['fields' => "id,name,status,effective_status,daily_budget,lifetime_budget,targeting{geo_locations,age_min,age_max},insights.time_range($range){".self::INSIGHTS.'}', 'limit' => 50]);
        $ads = $this->all($id.'/ads', ['fields' => "id,name,adset_id,status,effective_status,creative{thumbnail_url,body,title},insights.time_range($range){".self::INSIGHTS.'}', 'limit' => 100]);

        return $this->object($a, $c) + [
            'account' => $a->only(['id', 'name', 'currency']), 'objective' => $c['objective'] ?? null, 'buying_type' => $c['buying_type'] ?? null, 'bid_strategy' => $c['bid_strategy'] ?? null,
            'special_ad_categories' => array_values(array_diff($c['special_ad_categories'] ?? [], ['NONE'])), 'created_at' => $c['created_time'] ?? null,
            'daily_budget' => $a->fromMinor($c['daily_budget'] ?? 0), 'lifetime_budget' => $a->fromMinor($c['lifetime_budget'] ?? 0),
            'ad_sets' => array_map(fn ($s) => $this->object($a, $s) + [
                'daily_budget' => $a->fromMinor($s['daily_budget'] ?? 0), 'lifetime_budget' => $a->fromMinor($s['lifetime_budget'] ?? 0),
                'countries' => $s['targeting']['geo_locations']['countries'] ?? [], 'age_min' => $s['targeting']['age_min'] ?? null, 'age_max' => $s['targeting']['age_max'] ?? null,
                'figures' => $this->figures($s['insights']['data'][0] ?? []),
                'ads' => array_values(array_map(fn ($ad) => $this->object($a, $ad) + [
                    'thumbnail_url' => $ad['creative']['thumbnail_url'] ?? null, 'title' => $ad['creative']['title'] ?? null, 'body' => $ad['creative']['body'] ?? null,
                    'figures' => $this->figures($ad['insights']['data'][0] ?? []),
                ], array_filter($ads, fn ($ad) => ($ad['adset_id'] ?? null) === $s['id']))),
            ], $sets),
        ];
    }

    /** Every ad set of the account, across its campaigns, with figures for the last $days days. */
    public function adSets(MetaAdAccount $a, int $days, bool $fresh = false): array
    {
        return $this->cached($a, "adsets:$days", $fresh, function () use ($a, $days) {
            $rows = $this->all($a->external_id.'/adsets', ['fields' => 'id,name,status,effective_status,daily_budget,lifetime_budget,campaign{id,name}', 'limit' => 100]);
            $figures = $this->levelFigures($a, $days, 'adset');

            return array_map(fn ($s) => $this->object($a, $s) + [
                'campaign' => isset($s['campaign']['id']) ? ['id' => $s['campaign']['id'], 'name' => $s['campaign']['name'] ?? ''] : null,
                'daily_budget' => $a->fromMinor($s['daily_budget'] ?? 0), 'lifetime_budget' => $a->fromMinor($s['lifetime_budget'] ?? 0),
                'figures' => $this->figures($figures[$s['id']] ?? []),
            ], $rows);
        });
    }

    /** Every ad of the account, across its campaigns and ad sets. */
    public function ads(MetaAdAccount $a, int $days, bool $fresh = false): array
    {
        return $this->cached($a, "ads:$days", $fresh, function () use ($a, $days) {
            $rows = $this->all($a->external_id.'/ads', ['fields' => 'id,name,status,effective_status,campaign{id,name},adset{id,name},creative{thumbnail_url,title,body}', 'limit' => 100]);
            $figures = $this->levelFigures($a, $days, 'ad');

            return array_map(fn ($ad) => $this->object($a, $ad) + [
                'campaign' => isset($ad['campaign']['id']) ? ['id' => $ad['campaign']['id'], 'name' => $ad['campaign']['name'] ?? ''] : null,
                'ad_set' => isset($ad['adset']['id']) ? ['id' => $ad['adset']['id'], 'name' => $ad['adset']['name'] ?? ''] : null,
                'thumbnail_url' => $ad['creative']['thumbnail_url'] ?? null, 'title' => $ad['creative']['title'] ?? null, 'body' => $ad['creative']['body'] ?? null,
                'figures' => $this->figures($figures[$ad['id']] ?? []),
            ], $rows);
        });
    }

    /** Insights of every ad set or ad of the account in one request, keyed by its id. */
    private function levelFigures(MetaAdAccount $a, int $days, string $level): array
    {
        return collect($this->all($a->external_id.'/insights', ['level' => $level, 'fields' => $level.'_id,'.self::INSIGHTS, 'time_range' => json_encode($this->range($a, $days)), 'limit' => 200]))
            ->keyBy($level.'_id')->all();
    }

    public function analytics(MetaAdAccount $a, int $days, bool $fresh = false): array
    {
        $range = $this->range($a, $days);
        $meta = $this->cached($a, "analytics:$days", $fresh, fn () => [
            'totals' => $this->figures($this->call('GET', $a->external_id.'/insights', ['fields' => self::INSIGHTS, 'time_range' => json_encode($range)])['data'][0] ?? []),
            'by_day' => collect($this->all($a->external_id.'/insights', ['fields' => self::INSIGHTS, 'time_range' => json_encode($range), 'time_increment' => 1, 'limit' => 100]))
                ->keyBy('date_start')->map(fn ($r) => $this->figures($r))->all(),
        ]);
        $byDay = [];
        for ($d = Carbon::parse($range['since']); $d->lte($range['until']); $d->addDay()) {
            $byDay[] = ['date' => $d->toDateString()] + ($meta['by_day'][$d->toDateString()] ?? $this->figures([]));
        }

        return ['currency' => $a->currency, 'from' => $range['since'], 'to' => $range['until'], 'totals' => $meta['totals'], 'by_day' => $byDay, 'funnel' => $this->funnel($a, $range)];
    }

    /** What became of the chats that ads started, from our own inbox. */
    private function funnel(MetaAdAccount $a, array $range): array
    {
        $tz = $a->timezone ?: 'UTC';
        $period = [Carbon::parse($range['since'], $tz)->startOfDay()->utc(), Carbon::parse($range['until'], $tz)->endOfDay()->utc()];
        $leads = AdLead::query()->where('source_type', 'ad')->whereBetween('referred_at', $period);
        $contacts = (clone $leads)->distinct()->pluck('contact_id');
        $orders = Order::query()->whereIn('contact_id', $contacts)->whereBetween('created_at', [$period[0], now()]);

        return ['chats' => $leads->count(), 'people' => $contacts->count(), 'ordered' => $orders->distinct()->count('contact_id')];
    }

    // ── Changing ─────────────────────────────────────────────────────────────

    /** Switches a campaign, ad set or ad on or off. */
    public function setStatus(string $id, bool $on): void
    {
        [$a] = $this->owned($id);
        $this->call('POST', $id, ['status' => $on ? 'ACTIVE' : 'PAUSED']);
        $this->forget($a);
    }

    public function deleteCampaign(string $id): void
    {
        [$a] = $this->owned($id, 'objective'); // only campaigns have an objective, so nothing else can be deleted here
        $this->call('DELETE', $id);
        $this->forget($a);
    }

    /**
     * A campaign with one ad set and one ad that opens a WhatsApp chat. Everything is created switched off; if a step fails,
     * the half-made campaign is removed again.
     *
     * @param  array  $d  name, page_id, daily_budget, countries[], age_min, age_max, gender, special_ad_category, headline, text, image (bytes), ends_at
     * @return string campaign id
     */
    public function create(MetaAdAccount $a, array $d): string
    {
        $act = $a->external_id;
        $page = $this->pages->find($d['page_id']);
        $image = $this->call('POST', $act.'/adimages', ['bytes' => base64_encode($d['image'])]);
        $hash = collect($image['images'] ?? [])->first()['hash'] ?? throw new WhatsAppException('Facebook did not accept the picture.', null, 422);
        $campaign = (string) $this->call('POST', $act.'/campaigns', [
            'name' => $d['name'], 'objective' => 'OUTCOME_ENGAGEMENT', 'status' => 'PAUSED', 'is_adset_budget_sharing_enabled' => false,
            'special_ad_categories' => empty($d['special_ad_category']) ? [] : [$d['special_ad_category']],
            'special_ad_category_country' => empty($d['special_ad_category']) ? null : $d['countries'],
        ])['id'];
        try {
            $set = $this->call('POST', $act.'/adsets', [
                'name' => $d['name'], 'campaign_id' => $campaign, 'status' => 'PAUSED', 'daily_budget' => $a->toMinor((float) $d['daily_budget']),
                'billing_event' => 'IMPRESSIONS', 'optimization_goal' => 'CONVERSATIONS', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
                'destination_type' => 'WHATSAPP', 'promoted_object' => ['page_id' => $page['id']], 'end_time' => $d['ends_at'] ?? null,
                'targeting' => array_filter([
                    'geo_locations' => ['countries' => $d['countries']], 'age_min' => (int) $d['age_min'], 'age_max' => (int) $d['age_max'],
                    'genders' => ['men' => [1], 'women' => [2]][$d['gender'] ?? ''] ?? null, 'targeting_automation' => ['advantage_audience' => 0],
                ], fn ($v) => $v !== null),
            ])['id'];
            $creative = $this->call('POST', $act.'/adcreatives', ['name' => $d['name'], 'object_story_spec' => ['page_id' => $page['id'], 'link_data' => [
                'link' => 'https://api.whatsapp.com/send', 'message' => $d['text'], 'name' => $d['headline'], 'image_hash' => $hash,
                'call_to_action' => ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP']],
            ]]])['id'];
            $this->call('POST', $act.'/ads', ['name' => $d['name'], 'adset_id' => $set, 'creative' => ['creative_id' => $creative], 'status' => 'PAUSED']);
        } catch (WhatsAppException $e) {
            rescue(fn () => $this->call('DELETE', $campaign), fn () => Log::warning('[ads] half-made campaign not removed', ['campaign' => $campaign]), false);
            throw $e;
        }
        $this->forget($a);

        return $campaign;
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** @return array{0: MetaAdAccount, 1: array} the object, when it is in an ad account linked to this workspace */
    private function owned(string $id, string $fields = 'name'): array
    {
        $object = $this->call('GET', $id, ['fields' => 'id,account_id,'.$fields]);
        $account = MetaAdAccount::where('external_id', 'act_'.($object['account_id'] ?? ''))->first();
        if (! $account) {
            throw new WhatsAppException('This is not in one of your linked ad accounts.', null, 404);
        }

        return [$account, $object];
    }

    private function object(MetaAdAccount $a, array $o): array
    {
        return ['id' => $o['id'], 'name' => $o['name'] ?? '', 'is_on' => ($o['status'] ?? '') === 'ACTIVE', 'status' => strtolower($o['effective_status'] ?? $o['status'] ?? 'unknown')];
    }

    private function figures(array $r): array
    {
        $actions = collect($r['actions'] ?? [])->pluck('value', 'action_type');
        $chats = (int) ($actions[self::CHAT_ACTIONS[0]] ?? $actions[self::CHAT_ACTIONS[1]] ?? 0);
        $spend = round((float) ($r['spend'] ?? 0), 2);

        return ['spend' => $spend, 'conversations' => $chats, 'cost_per_conversation' => $chats ? round($spend / $chats, 2) : null,
            'impressions' => (int) ($r['impressions'] ?? 0), 'reach' => (int) ($r['reach'] ?? 0), 'link_clicks' => (int) ($r['inline_link_clicks'] ?? 0), 'ctr' => round((float) ($r['ctr'] ?? 0), 2)];
    }

    /** @return array{since: string, until: string} whole days in the ad account's time zone, as Meta counts them */
    private function range(MetaAdAccount $a, int $days): array
    {
        $today = now($a->timezone ?: 'UTC');

        return ['since' => $today->copy()->subDays($days - 1)->toDateString(), 'until' => $today->toDateString()];
    }

    private function cached(MetaAdAccount $a, string $key, bool $fresh, callable $read): array
    {
        $key = 'meta-ads:'.$a->id.':'.Cache::get('meta-ads-v:'.$a->id, 0).':'.$key;
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CACHE_SECONDS, $read);
    }

    private function forget(MetaAdAccount $a): void
    {
        Cache::put('meta-ads-v:'.$a->id, now()->getTimestampMs(), 3600);
    }

    /** Every page of a list, up to 500 rows. */
    private function all(string $path, array $query): array
    {
        $rows = [];
        for ($i = 0; $i < 5; $i++) {
            $res = $this->call('GET', $path, $query);
            array_push($rows, ...($res['data'] ?? []));
            $after = isset($res['paging']['next']) ? ($res['paging']['cursors']['after'] ?? null) : null;
            if (! $after || count($rows) >= 500) {
                break;
            }
            $query['after'] = $after;
        }

        return $rows;
    }

    private function call(string $method, string $path, array $data = []): array
    {
        $token = $this->accounts->token($this->accounts->accountOrFail(OAuthAccountService::META));

        $url = config('services.meta.graph_url').'/'.config('services.meta.ads_version').'/'.$path;

        return $this->graph->graphWithToken($token, $method, $url, array_filter($data, fn ($v) => $v !== null), 'Facebook did not accept the request.');
    }
}
