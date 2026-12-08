<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Services\Subscriptions\BillingException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta's WhatsApp charges for a date range (port of meta-charges.service + constants/meta-charges).
 *
 * Primary source: Meta's own `pricing_analytics` on the WABA (never recomputed from a rate card).
 * When the channel isn't connected or Meta refuses the read, the same shape is returned as a
 * local estimate from our outbound messages, bucketed by template category (MARKETING / UTILITY /
 * AUTHENTICATION; free-form replies = SERVICE), with `cost` null.
 */
class MetaChargesService
{
    public const LOOKBACK_DAYS = 365;

    public const METRICS = '["COST","VOLUME"]';

    public const DIMENSIONS = '["PRICING_CATEGORY","PRICING_TYPE","COUNTRY"]';

    public const GRANULARITY = 'DAILY';

    public const UNKNOWN_KEY = 'UNKNOWN';

    public const COST_DECIMALS = 6;

    public const INVALID_RANGE_MESSAGE = 'The start date must be on or before the end date.';

    public const FUTURE_RANGE_MESSAGE = 'The date range starts in the future.';

    public const LOOKBACK_MESSAGE = 'Meta keeps charges for the last 12 months. Pick a later start date.';

    public const META_ERROR_MESSAGE = 'Meta could not return your charges';

    private static function empty(): array
    {
        return ['cost' => 0.0, 'volume' => 0, 'paid_volume' => 0, 'free_volume' => 0];
    }

    private static function add(array &$row, array $point): void
    {
        $volume = (int) ($point['volume'] ?? 0);
        $row['volume'] += $volume;
        if (($point['pricing_type'] ?? null) === 'REGULAR') {
            $row['paid_volume'] += $volume;
        } else {
            $row['free_volume'] += $volume;
        }
        $row['cost'] = round(($row['cost'] ?? 0) + (float) ($point['cost'] ?? 0), self::COST_DECIMALS);
    }

    public function charges(string $businessId, string $fromDate, string $toDate): array
    {
        $business = Business::query()->find($businessId);
        $zone = $this->zone($business?->timezone);
        $now = CarbonImmutable::now($zone);
        $from = CarbonImmutable::parse($fromDate, $zone)->startOfDay();
        $to = CarbonImmutable::parse($toDate, $zone)->startOfDay();

        if ($from->gt($to)) {
            throw new BillingException(self::INVALID_RANGE_MESSAGE);
        }
        if ($from->gt($now)) {
            throw new BillingException(self::FUTURE_RANGE_MESSAGE);
        }
        if ($from->lt($now->startOfDay()->subDays(self::LOOKBACK_DAYS - 1))) {
            throw new BillingException(self::LOOKBACK_MESSAGE);
        }

        $lastDay = $to->min($now->startOfDay());
        $end = $to->addDay()->min($now);

        $source = 'meta';
        $currency = null;
        $metaError = null;
        $points = [];
        if ($business?->waba_id && $business->access_token) {
            try {
                $node = $this->fetchPricingAnalytics($business, $from->getTimestamp(), $end->getTimestamp());
                $currency = $node['currency'] ?? null;
                foreach ($node['pricing_analytics']['data'] ?? [] as $d) {
                    foreach ($d['data_points'] ?? [] as $p) {
                        $points[] = $p;
                    }
                }
            } catch (BillingException $e) {
                $metaError = $e->getMessage();
                $source = 'estimate';
            }
        } else {
            $source = 'estimate';
        }
        if ($source === 'estimate') {
            $points = $this->localPoints($businessId, $from, $end);
        }

        $costAvailable = $source === 'meta' && collect($points)->every(fn ($p) => is_numeric($p['cost'] ?? null));

        $daily = [];
        for ($day = $from; $day->lte($lastDay); $day = $day->addDay()) {
            $date = $day->toDateString();
            $daily[$date] = ['date' => $date] + self::empty() + ['cost_by_category' => [], 'volume_by_category' => []];
        }
        $firstDate = $from->toDateString();
        $lastDate = $lastDay->toDateString();
        $totals = self::empty();
        $byCategory = [];
        $byCountry = [];

        foreach ($points as $point) {
            self::add($totals, $point);
            $category = $point['pricing_category'] ?? self::UNKNOWN_KEY;
            $byCategory[$category] ??= ['category' => $category] + self::empty();
            self::add($byCategory[$category], $point);
            $country = $point['country'] ?? self::UNKNOWN_KEY;
            $byCountry[$country] ??= ['country' => $country] + self::empty();
            self::add($byCountry[$country], $point);

            $date = CarbonImmutable::createFromTimestamp((int) ((($point['start'] ?? 0) + ($point['end'] ?? 0)) / 2), $zone)->toDateString();
            $date = max($firstDate, min($lastDate, $date));
            if (! isset($daily[$date])) {
                continue;
            }
            self::add($daily[$date], $point);
            $daily[$date]['cost_by_category'][$category] = round(($daily[$date]['cost_by_category'][$category] ?? 0) + (float) ($point['cost'] ?? 0), self::COST_DECIMALS);
            $daily[$date]['volume_by_category'][$category] = ($daily[$date]['volume_by_category'][$category] ?? 0) + (int) ($point['volume'] ?? 0);
        }

        $sort = fn (array $a, array $b) => (($b['cost'] ?? 0) <=> ($a['cost'] ?? 0)) ?: ($b['volume'] <=> $a['volume']);
        $byCategory = array_values($byCategory);
        usort($byCategory, $sort);
        $byCountry = array_values($byCountry);
        usort($byCountry, $sort);

        return [
            'source' => $source,
            'meta_error' => $metaError,
            'currency' => $currency,
            'cost_available' => $costAvailable,
            'timezone' => $zone,
            'from_date' => $firstDate,
            'to_date' => $to->toDateString(),
            'totals' => array_merge($totals, $costAvailable ? [] : ['cost' => null]),
            'by_category' => array_map(fn ($r) => array_merge($r, $costAvailable ? [] : ['cost' => null]), $byCategory),
            'by_country' => array_map(fn ($r) => array_merge($r, $costAvailable ? [] : ['cost' => null]), $byCountry),
            'daily' => array_values(array_map(fn ($r) => $costAvailable ? $r : array_merge($r, ['cost' => null, 'cost_by_category' => []]), $daily)),
        ];
    }

    private function zone(?string $tz): string
    {
        try {
            return $tz ? (new \DateTimeZone($tz))->getName() : 'UTC';
        } catch (\Throwable) {
            return 'UTC';
        }
    }

    private function fetchPricingAnalytics(Business $business, int $start, int $end): array
    {
        $field = "pricing_analytics.start({$start}).end({$end}).granularity(".self::GRANULARITY.')'
            .'.metric_types('.self::METRICS.').dimensions('.self::DIMENSIONS.')';
        $url = rtrim((string) config('services.meta.graph_url', 'https://graph.facebook.com'), '/')
            .'/'.config('services.meta.graph_version', 'v23.0').'/'.$business->waba_id;

        try {
            $response = Http::timeout(20)->connectTimeout(10)->acceptJson()
                ->get($url, ['fields' => 'currency,'.$field, 'access_token' => $business->access_token]);
        } catch (\Throwable $e) {
            throw new BillingException(self::META_ERROR_MESSAGE.'.');
        }
        $body = $response->json() ?? [];
        if ($response->successful() && empty($body['error'])) {
            return $body;
        }
        Log::warning('[meta-charges] Meta refused the pricing analytics read', [
            'business_id' => $business->id, 'status' => $response->status(), 'code' => $body['error']['code'] ?? null,
        ]);
        $message = $body['error']['error_user_msg'] ?? $body['error']['message'] ?? null;

        throw new BillingException($message ? self::META_ERROR_MESSAGE.': '.$message : self::META_ERROR_MESSAGE.'.');
    }

    /** Local estimate: one point per outbound message, category from its template (else SERVICE). */
    private function localPoints(string $businessId, CarbonImmutable $from, CarbonImmutable $end): array
    {
        $rows = DB::table('messages')
            ->leftJoin('message_templates', 'message_templates.id', '=', 'messages.template_id')
            ->leftJoin('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'conversations.contact_id')
            ->where('messages.business_id', $businessId)
            ->where('messages.direction', 'outbound')
            ->where('messages.status', '!=', 'failed')
            ->where('messages.created_at', '>=', $from->utc()->format('Y-m-d H:i:s'))
            ->where('messages.created_at', '<', $end->utc()->addSecond()->format('Y-m-d H:i:s'))
            ->select(['messages.created_at', 'messages.type', 'message_templates.category', 'contacts.country_code'])
            ->orderBy('messages.created_at')
            ->cursor();

        $points = [];
        foreach ($rows as $row) {
            $category = $row->type === 'template' ? strtoupper((string) ($row->category ?: self::UNKNOWN_KEY)) : 'SERVICE';
            $ts = CarbonImmutable::parse($row->created_at, 'UTC')->getTimestamp();
            $points[] = [
                'start' => $ts, 'end' => $ts, 'volume' => 1, 'cost' => null,
                'pricing_category' => $category,
                'pricing_type' => $category === 'SERVICE' ? 'FREE_CUSTOMER_SERVICE' : 'REGULAR',
                'country' => $row->country_code ? '+'.ltrim((string) $row->country_code, '+') : self::UNKNOWN_KEY,
            ];
        }

        return $points;
    }
}
