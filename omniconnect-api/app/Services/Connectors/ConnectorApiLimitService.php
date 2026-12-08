<?php

namespace App\Services\Connectors;

use App\Models\Business;
use App\Models\ConnectorApiBusinessLimit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription-plan based monthly quota + short-window per-group rate limits for the public API.
 * Effective limits, in priority order: active custom override → active subscription plan →
 * trial defaults (within trial) → inactive (no access).
 */
class ConnectorApiLimitService
{
    public const GROUPS = ['contacts', 'messages_read', 'messages_send', 'conversations', 'templates',
        'campaigns', 'analytics', 'media', 'operators', 'general'];

    private const DEFAULT_WINDOW = 10;

    private const STARTER = ['monthly' => 10000, 'window' => 10, 'groups' => [
        'contacts' => 10, 'messages_read' => 10, 'messages_send' => 30, 'conversations' => 10, 'templates' => 30,
        'campaigns' => 30, 'analytics' => 30, 'media' => 30, 'operators' => 30, 'general' => 30,
    ]];

    private const TRIAL = ['monthly' => 1000, 'window' => 10, 'groups' => [
        'contacts' => 5, 'messages_read' => 5, 'messages_send' => 10, 'conversations' => 5, 'templates' => 10,
        'campaigns' => 10, 'analytics' => 10, 'media' => 10, 'operators' => 10, 'general' => 10,
    ]];

    public function __construct(private ConnectorApiUsageService $usage) {}

    private function build(bool $active, ?string $tier, ?int $monthly, int $window, array $groups, string $source): array
    {
        return ['active' => $active, 'tier' => $tier, 'monthly_limit' => $monthly, 'window_seconds' => $window,
            'groups' => $groups, 'source' => $source];
    }

    public function resolve(string $businessId): array
    {
        $now = now();
        $override = ConnectorApiBusinessLimit::withoutGlobalScope('business')
            ->where('business_id', $businessId)->where('is_custom_override', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $now))
            ->orderByDesc('created_at')->first();
        if ($override) {
            $groups = [];
            foreach (self::GROUPS as $g) {
                $groups[$g] = (int) $override->{$g.'_rate_limit'};
            }

            return $this->build(true, $override->limit_tier, (int) $override->monthly_api_call_limit,
                max(1, (int) $override->rate_limit_window_seconds), $groups, 'override');
        }

        $plan = $this->activePlan($businessId);
        if ($plan === false) {
            // Subscription tables are not installed: behave like the starter plan.
            return $this->fromDefaults(self::STARTER, 'starter', 'plan_fallback');
        }
        if ($plan !== null) {
            return $this->fromPlan($plan);
        }

        $business = Business::find($businessId);
        if ($business?->trial_ends_at && $business->trial_ends_at->isFuture()) {
            return $this->fromDefaults(self::TRIAL, 'trial', 'trial');
        }

        return $this->build(false, null, null, self::DEFAULT_WINDOW, array_fill_keys(self::GROUPS, 0), 'inactive');
    }

    private function fromDefaults(array $d, string $tier, string $source): array
    {
        $cfg = (array) config('services.connector_api.defaults', []);
        $groups = array_merge($d['groups'], (array) ($cfg['groups'] ?? []));

        return $this->build(true, $tier, (int) ($cfg['monthly_limit'] ?? $d['monthly']),
            (int) ($cfg['window_seconds'] ?? $d['window']), $groups, $source);
    }

    /** @return object|null|false plan row; null = no active subscription; false = tables missing */
    private function activePlan(string $businessId): object|null|false
    {
        if (! Schema::hasTable('subscriptions') || ! Schema::hasTable('subscription_plans')) {
            return false;
        }
        $sub = DB::table('subscriptions')->where('business_id', $businessId)
            ->whereIn('status', ['active', 'authenticated'])->orderByDesc('created_at')->first();
        if (! $sub) {
            return null;
        }
        $plan = DB::table('subscription_plans')->where('plan_name', $sub->plan_name)
            ->where('billing_cycle', $sub->billing_cycle)->first();
        if (! $plan) {
            Log::warning('Active subscription has no matching plan; using starter connector limits', ['business_id' => $businessId]);

            return (object) [];
        }

        return $plan;
    }

    private function fromPlan(object $plan): array
    {
        $num = fn ($v, $fallback) => is_numeric($v) && $v >= 0 ? (int) $v : $fallback;
        $general = $num($plan->connector_general_rate_limit ?? null, self::STARTER['groups']['general']);
        $groups = ['general' => $general];
        foreach (self::GROUPS as $g) {
            if ($g === 'general') {
                continue;
            }
            $v = $plan->{'connector_'.$g.'_rate_limit'} ?? null;
            $groups[$g] = $v !== null ? $num($v, $general) : ($general ?: self::STARTER['groups'][$g]);
        }
        $configured = isset($plan->connector_monthly_api_call_limit);

        return $this->build(true, $plan->connector_api_limit_tier ?? 'starter',
            $configured ? $num($plan->connector_monthly_api_call_limit, self::STARTER['monthly']) : self::STARTER['monthly'],
            max(1, $num($plan->connector_rate_limit_window_seconds ?? null, self::DEFAULT_WINDOW)),
            $groups, $configured ? 'plan' : 'plan_fallback');
    }

    /** Maps a public API path to its rate-limit group. */
    public static function groupForPath(string $path): string
    {
        $p = strtolower(explode('?', $path)[0]);

        return match (true) {
            str_contains($p, '/messages/') && str_ends_with($p, '/media') => 'media',
            str_contains($p, '/messages/send') => 'messages_send',
            str_contains($p, '/messages') => 'messages_read',
            str_contains($p, '/contacts') => 'contacts',
            str_contains($p, '/conversations') => 'conversations',
            str_contains($p, '/message-templates') => 'templates',
            str_contains($p, '/campaigns') => 'campaigns',
            str_contains($p, '/analytics') => 'analytics',
            str_contains($p, '/operators') => 'operators',
            str_contains($p, '/media') => 'media',
            default => 'general',
        };
    }

    /**
     * Atomic fixed-window counter per (business, token, group, window) in the cache store.
     *
     * @return array{allowed: bool, count: int, limit: int, remaining: int, window_seconds: int, reset_at: Carbon}
     */
    public function hit(string $businessId, ?string $tokenId, string $group, int $limit, int $windowSeconds): array
    {
        $window = max(1, $windowSeconds);
        $start = intdiv(time(), $window) * $window;
        $key = "connector_api_rl:{$businessId}:".($tokenId ?? '-').":{$group}:{$start}";
        $store = cache()->store();
        $store->add($key, 0, $window + 5);
        $count = (int) $store->increment($key);

        return [
            'allowed' => $count <= $limit, 'count' => $count, 'limit' => $limit,
            'remaining' => max(0, $limit - $count), 'window_seconds' => $window,
            'reset_at' => Carbon::createFromTimestamp($start + $window),
        ];
    }

    /** Resolve limits + run the monthly then rate checks. */
    public function assertAllowed(string $businessId, ?string $tokenId, string $path): array
    {
        $limits = $this->resolve($businessId);
        if (! $limits['active']) {
            return ['allowed' => false, 'reason' => 'subscription_inactive', 'limits' => $limits];
        }

        $used = $this->usage->monthlyTotal($businessId);
        $monthly = ['allowed' => $limits['monthly_limit'] === null || $used < $limits['monthly_limit'],
            'used' => $used, 'limit' => $limits['monthly_limit']];
        if (! $monthly['allowed']) {
            return ['allowed' => false, 'reason' => 'monthly_limit_exceeded', 'limits' => $limits, 'monthly' => $monthly];
        }

        $group = self::groupForPath($path);
        $rate = $this->hit($businessId, $tokenId, $group, (int) ($limits['groups'][$group] ?? $limits['groups']['general']), $limits['window_seconds']);

        return ['allowed' => $rate['allowed'], 'reason' => $rate['allowed'] ? null : 'rate_limit_exceeded',
            'limits' => $limits, 'monthly' => $monthly, 'rate' => $rate, 'group' => $group];
    }

    /** GET /connectors/api/usage */
    public function usageOverview(string $businessId): array
    {
        $limits = $this->resolve($businessId);
        $usage = $this->usage->monthly($businessId);
        $monthly = $limits['active'] ? $limits['monthly_limit'] : null;

        return [
            'current_month' => $usage['month_key'],
            'limit_tier' => $limits['active'] ? $limits['tier'] : null,
            'monthly_limit' => $monthly,
            'monthly_used' => $usage['total_calls'],
            'monthly_remaining' => $monthly !== null ? max(0, $monthly - $usage['total_calls']) : null,
            'total_calls' => $usage['total_calls'],
            'successful_calls' => $usage['successful_calls'],
            'failed_calls' => $usage['failed_calls'],
            'rate_limited_calls' => $usage['rate_limited_calls'],
            'rate_limit_window_seconds' => $limits['active'] ? $limits['window_seconds'] : null,
            'rate_limits_by_group' => $limits['active'] ? $limits['groups'] : null,
            'current_subscription_plan' => $limits['source'] === 'trial' ? 'trial' : ($limits['active'] ? $limits['tier'] : null),
            'has_custom_override' => $limits['source'] === 'override',
            'last_call_at' => $usage['last_call_at'],
        ];
    }

    /** GET /connectors/api/limits */
    public function limitsView(string $businessId): array
    {
        $l = $this->resolve($businessId);

        return [
            'active' => $l['active'],
            'limit_tier' => $l['tier'],
            'monthly_api_call_limit' => $l['monthly_limit'],
            'rate_limit_window_seconds' => $l['window_seconds'],
            'rate_limits_by_group' => $l['groups'],
            'source' => $l['source'],
            'has_custom_override' => $l['source'] === 'override',
        ];
    }
}
