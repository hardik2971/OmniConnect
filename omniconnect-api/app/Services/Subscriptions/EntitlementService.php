<?php

namespace App\Services\Subscriptions;

use App\Models\Business;
use App\Models\PhoneCall;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * "What does this business unlock, and how much of it has it used?"
 * Port of entitlements.service + usage-metrics.service + connector-usage.service (+ automation usage reads).
 *
 * Access is binary: a live subscription (active|authenticated) or an unexpired trial
 * (`businesses.trial_ends_at`) unlocks the plan's entitlements; anything else gets DENIED.
 * Usage is computed from other modules' tables by name, each guarded by Schema::hasTable.
 */
class EntitlementService
{
    /** Connector key → its connection table (one row per connected business). */
    public const INTEGRATION_TABLES = [
        'razorpay' => 'razorpay_connections',
        'creem' => 'creem_connections',
        'google' => 'google_connections',
        'hubspot' => 'hubspot_connections',
        'shopify' => 'shopify_connections',
        'woocommerce' => 'woocommerce_connections',
    ];

    /** Limit key → usage metric key in usage(). */
    public const LIMIT_METRICS = [
        'campaigns_per_month' => 'campaigns',
        'automation_triggers_per_month' => 'automation_triggers',
        'seats_included' => 'team_members',
        'api_calls_per_month' => 'api_calls',
        'webhook_endpoints' => 'webhooks',
        'ai_replies_per_month' => 'ai_agent_replies',
        'chatbots_max' => 'chatbots',
        'contacts_max' => 'contacts',
        'segments_max' => 'segments',
        'integrations_max' => 'integrations',
        'campaign_messages_per_month' => 'campaign_messages',
        'channels_max' => 'channels',
        'api_keys_max' => 'api_keys',
        'knowledge_bases_max' => 'knowledge_bases',
        'phone_lines_max' => 'phone_lines',
        'voice_minutes_per_month' => 'voice_minutes',
    ];

    private static array $tableCache = [];

    private static array $columnCache = [];

    // ── Access ────────────────────────────────────────────────────────────────

    public function activeSubscription(string $businessId): ?Subscription
    {
        return Subscription::system()
            ->where('business_id', $businessId)
            ->whereIn('status', PlanCatalog::ACCESS_STATUSES)
            ->orderByDesc('created_at')
            ->first();
    }

    public function trialEndsAt(string $businessId): ?CarbonInterface
    {
        return Business::query()->find($businessId)?->trial_ends_at;
    }

    public function hasLiveAccess(string $businessId): bool
    {
        if ($this->activeSubscription($businessId)) {
            return true;
        }
        $endsAt = $this->trialEndsAt($businessId);

        return $endsAt !== null && $endsAt->isFuture();
    }

    /**
     * Effective entitlements: the subscriber's tier (its plan row, keys missing there taken from
     * config/plans.php), Pro for a trial, DENIED otherwise. `plan` names the tier (null when lapsed).
     */
    public function resolve(string $businessId): array
    {
        if (! $this->hasLiveAccess($businessId)) {
            return PlanCatalog::deniedEntitlements() + ['plan' => null, 'is_trial' => false];
        }
        $sub = $this->activeSubscription($businessId);
        if (! $sub) {
            return PlanCatalog::fullEntitlements() + ['plan' => PlanCatalog::DEFAULT_TIER, 'is_trial' => true];
        }
        $tier = PlanCatalog::isTier($sub->plan_name) ? $sub->plan_name : PlanCatalog::DEFAULT_TIER;

        return $this->planEntitlements($tier, $sub->billing_cycle) + ['plan' => $tier, 'is_trial' => false];
    }

    /** A tier's entitlements: the stored plan row over the catalogue defaults. */
    public function planEntitlements(string $tier, string $cycle = 'monthly'): array
    {
        $defaults = PlanCatalog::tierEntitlements($tier);
        $stored = SubscriptionPlan::findFor($tier, $cycle)?->entitlements;
        if (! is_array($stored) || ! isset($stored['limits'], $stored['features'])) {
            return $defaults;
        }

        return [
            'limits' => array_replace($defaults['limits'], (array) $stored['limits']),
            'features' => array_replace($defaults['features'], (array) $stored['features']),
            'channel_types' => isset($stored['channel_types']) && is_array($stored['channel_types']) ? array_values($stored['channel_types']) : $defaults['channel_types'],
            'chatbot_node_types' => $defaults['chatbot_node_types'],
        ];
    }

    /** The tier the business is on now (trial = Pro), or null when it has no access. */
    public function currentTier(string $businessId): ?string
    {
        return $this->resolve($businessId)['plan'] ?? null;
    }

    // ── Interface used by other modules ──────────────────────────────────────

    /**
     * A business that never had a trial window nor any subscription row (created outside sign-up:
     * seeds, imports, tests). Sign-up always stamps `trial_ends_at`, so this is never a lapsed
     * account; count caps treat it as being on the trial defaults instead of locking it out.
     */
    public function isUnprovisioned(string $businessId): bool
    {
        return $this->trialEndsAt($businessId) === null
            && ! Subscription::system()->withTrashed()->where('business_id', $businessId)->exists();
    }

    /** Limits used by count caps: the resolved plan, or the trial defaults for an unprovisioned business. */
    public function effectiveLimits(string $businessId): array
    {
        if (! $this->hasLiveAccess($businessId) && $this->isUnprovisioned($businessId)) {
            return PlanCatalog::fullEntitlements()['limits'];
        }

        return $this->resolve($businessId)['limits'] ?? [];
    }

    /** The plan's cap for a limit key; null = unlimited (also for unknown keys). */
    public function limitFor(string $businessId, string $key): ?int
    {
        $limits = $this->effectiveLimits($businessId);
        if (! array_key_exists($key, $limits) || $limits[$key] === null) {
            return null;
        }

        return (int) $limits[$key];
    }

    /**
     * May the business add `$adding` more units of a count-capped resource (seats, contacts,
     * segments, campaigns…)? `$adding = 0` re-checks a unit already counted (e.g. accepting an
     * invitation whose pending seat is already in the count): allowed while used ≤ limit.
     * Lapsed accounts → subscription_required; null limit → unlimited.
     */
    public function checkLimit(string $businessId, string $limitKey, int $adding = 1): array
    {
        $base = ['feature' => $limitKey];
        if (! $this->hasLiveAccess($businessId) && ! $this->isUnprovisioned($businessId)) {
            return $base + ['allowed' => false, 'reason' => 'subscription_required'];
        }
        $limit = $this->limitFor($businessId, $limitKey);
        if ($limit === null) {
            return $base + ['allowed' => true, 'reason' => null, 'limit' => null, 'used' => null];
        }
        $used = $this->usedFor($businessId, $limitKey);
        $allowed = $used + max(0, $adding) <= $limit;

        return $base + ['allowed' => $allowed, 'reason' => $allowed ? null : 'plan_limit_reached', 'limit' => $limit, 'used' => $used];
    }

    /**
     * Request-gate flavour of check() (used by EnsureEntitlement and enforceFeature): an
     * unprovisioned business is on the trial defaults instead of being denied.
     */
    public function gate(string $businessId, string $feature): array
    {
        if (! $this->hasLiveAccess($businessId) && $this->isUnprovisioned($businessId)) {
            if (array_key_exists($feature, self::LIMIT_METRICS)) {
                return $this->checkLimit($businessId, $feature, 1);
            }

            return ['allowed' => true, 'reason' => null, 'feature' => $feature];
        }

        return $this->check($businessId, $feature);
    }

    /**
     * checkLimit() that throws the reference's 402/403 envelope (PlanLimitException).
     * `$message` may use {limit} and {used}.
     */
    public function enforceLimit(string $businessId, string $limitKey, int $adding = 1, ?string $message = null): void
    {
        $result = $this->checkLimit($businessId, $limitKey, $adding);
        if (! $result['allowed']) {
            $result['plan'] ??= $this->currentTier($businessId);
            $result['needed'] = (int) ($result['used'] ?? 0) + max(1, $adding);
            throw PlanLimitException::fromCheck($result, $limitKey, $message);
        }
    }

    /**
     * Feature gate that throws PLAN_UPGRADE_REQUIRED / SUBSCRIPTION_REQUIRED. Like the count caps,
     * an unprovisioned business is treated as being on the trial (every feature on).
     */
    public function enforceFeature(string $businessId, string $feature, ?string $message = null): void
    {
        $result = $this->gate($businessId, $feature);
        if (! $result['allowed']) {
            $result['plan'] ??= $this->currentTier($businessId);
            throw PlanLimitException::fromCheck($result, $feature, null, $message);
        }
    }

    /**
     * Can the business use `$feature`? Accepts:
     *  - 'access'                        → live subscription or trial
     *  - a feature key (PlanCatalog::FEATURE_KEYS, e.g. 'scheduled_reports')
     *  - a limit key (PlanCatalog::LIMIT_KEYS, e.g. 'contacts_max') → one more unit allowed?
     *  - 'integration:<razorpay|creem|google|hubspot|shopify>' → a connection slot (reconnect always allowed)
     *  - 'chatbot_node:<type>'           → node type allowed in the builder
     *  - 'channel:<type>'                → channel type (telegram, email…) can be connected
     * Returns ['allowed' => bool, 'reason' => ?string, ...] with reason one of
     * subscription_required | plan_upgrade_required | plan_limit_reached.
     */
    public function check(string $businessId, string $feature): array
    {
        $entitlements = $this->resolve($businessId);
        $live = $this->hasLiveAccess($businessId);

        if (! $live) {
            return ['allowed' => false, 'reason' => 'subscription_required', 'feature' => $feature];
        }
        if ($feature === 'access') {
            return ['allowed' => true, 'reason' => null, 'feature' => $feature];
        }

        if (str_starts_with($feature, 'integration:')) {
            $key = substr($feature, strlen('integration:'));
            $limit = $entitlements['limits']['integrations_max'] ?? null;
            $used = $this->countIntegrations($businessId);
            if ($limit === null || $this->isIntegrationConnected($businessId, $key)) {
                return ['allowed' => true, 'reason' => null, 'feature' => $feature, 'limit' => $limit, 'used' => $used];
            }

            return [
                'allowed' => $used < (int) $limit,
                'reason' => $used < (int) $limit ? null : 'plan_limit_reached',
                'feature' => $feature, 'limit' => (int) $limit, 'used' => $used,
            ];
        }

        if (str_starts_with($feature, 'chatbot_node:')) {
            $type = substr($feature, strlen('chatbot_node:'));
            $allowed = in_array($type, $entitlements['chatbot_node_types'] ?? [], true);

            return ['allowed' => $allowed, 'reason' => $allowed ? null : 'plan_upgrade_required', 'feature' => $feature];
        }

        if (str_starts_with($feature, 'channel:')) {
            $allowed = in_array(substr($feature, strlen('channel:')), $entitlements['channel_types'] ?? PlanCatalog::CHANNEL_TYPES, true);

            return ['allowed' => $allowed, 'reason' => $allowed ? null : 'plan_upgrade_required', 'feature' => $feature];
        }

        if (in_array($feature, PlanCatalog::FEATURE_KEYS, true) || array_key_exists($feature, $entitlements['features'] ?? [])) {
            $allowed = (bool) ($entitlements['features'][$feature] ?? false);

            return ['allowed' => $allowed, 'reason' => $allowed ? null : 'plan_upgrade_required', 'feature' => $feature];
        }

        if (array_key_exists($feature, self::LIMIT_METRICS)) {
            $limit = $entitlements['limits'][$feature] ?? null;
            if ($limit === null) {
                return ['allowed' => true, 'reason' => null, 'feature' => $feature, 'limit' => null, 'used' => null];
            }
            $used = $this->usedFor($businessId, $feature);
            $allowed = $used < (int) $limit;

            return [
                'allowed' => $allowed, 'reason' => $allowed ? null : 'plan_limit_reached',
                'feature' => $feature, 'limit' => (int) $limit, 'used' => $used,
            ];
        }

        // Unknown key: fail open (a typo must not lock a working feature).
        return ['allowed' => true, 'reason' => null, 'feature' => $feature];
    }

    /** "Usage this month" card: { metric: { used, limit } } for the 10 reference metrics. */
    public function usage(string $businessId): array
    {
        $limits = $this->resolve($businessId)['limits'];
        $result = [];
        foreach (self::LIMIT_METRICS as $limitKey => $metric) {
            $result[$metric] = [
                'used' => $this->safe(fn () => $this->usedFor($businessId, $limitKey)),
                'limit' => $limits[$limitKey] ?? null,
            ];
        }

        return [
            'campaigns' => $result['campaigns'],
            'automation_triggers' => $result['automation_triggers'],
            'chatbots' => $result['chatbots'],
            'team_members' => $result['team_members'],
            'ai_agent_replies' => $result['ai_agent_replies'],
            'api_calls' => $result['api_calls'],
            'contacts' => $result['contacts'],
            'segments' => $result['segments'],
            'webhooks' => $result['webhooks'],
            'integrations' => $result['integrations'],
            'campaign_messages' => $result['campaign_messages'],
            'channels' => $result['channels'],
            'api_keys' => $result['api_keys'],
            'knowledge_bases' => $result['knowledge_bases'],
            'phone_lines' => $result['phone_lines'],
            'voice_minutes' => $result['voice_minutes'],
        ];
    }

    // ── Usage sources ─────────────────────────────────────────────────────────

    public function usedFor(string $businessId, string $limitKey): int
    {
        $monthStart = now()->startOfMonth();
        $monthKey = now()->format('Y-m');

        return match ($limitKey) {
            // Reference countCampaignsLast30Days: campaigns published (sent/scheduled) in the last 30 days incl. today.
            'campaigns_per_month' => $this->count('campaigns', $businessId, fn ($q) => $q->where('published_at', '>=', now()->subDays(29)->startOfDay())),
            'automation_triggers_per_month' => $this->sumMonthly('automation_trigger_usages', $businessId, $monthKey, 'count'),
            'seats_included' => (int) DB::table('business_user')->where('business_id', $businessId)->where('is_active', true)->count(),
            'api_calls_per_month' => $this->sumMonthly('connector_api_usages', $businessId, $monthKey, 'total_calls'),
            'webhook_endpoints' => $this->count('connector_webhooks', $businessId),
            'ai_replies_per_month' => $this->count('messages', $businessId, fn ($q) => $q
                ->where('direction', 'outbound')->where('sender_type', 'ai')->where('created_at', '>=', $monthStart))
                // Every answer of a voice bot on the phone is an AI reply too.
                + $this->count('phone_call_turns', $businessId, fn ($q) => $q->where('is_ai', true)->where('created_at', '>=', $monthStart))
                // So is every Comment to DM check the AI made on the platform's key (own keys aren't capped).
                + $this->count('ai_usage_logs', $businessId, fn ($q) => $q->where('feature', 'comment_dm')->where('own_key', false)
                    ->where('status', 'ok')->where('created_at', '>=', $monthStart)),
            'chatbots_max' => $this->count('bot_flows', $businessId),
            'contacts_max' => $this->count('contacts', $businessId),
            'segments_max' => $this->count('segments', $businessId),
            'integrations_max' => $this->countIntegrations($businessId),
            'campaign_messages_per_month' => $this->sumWhere('campaigns', 'total_recipients', $businessId, fn ($q) => $q->where('published_at', '>=', $monthStart)),
            'channels_max' => $this->count('channel_connections', $businessId, fn ($q) => $q->where('status', 'connected')),
            'api_keys_max' => $this->count('connector_api_tokens', $businessId, fn ($q) => $q->whereNull('revoked_at')
                ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))),
            'knowledge_bases_max' => $this->count('knowledge_bases', $businessId),
            'phone_lines_max' => $this->count('phone_lines', $businessId, fn ($q) => $q->where('status', 'connected')),
            // Every call rounded up to the full minute, the same count the calls page shows.
            'voice_minutes_per_month' => $this->hasTable('phone_calls') ? PhoneCall::monthMinutes($businessId) : 0,
            default => 0,
        };
    }

    public function isIntegrationConnected(string $businessId, string $key): bool
    {
        $table = self::INTEGRATION_TABLES[$key] ?? null;

        return $table !== null && $this->count($table, $businessId) > 0;
    }

    public function countIntegrations(string $businessId): int
    {
        $n = 0;
        foreach (array_keys(self::INTEGRATION_TABLES) as $key) {
            $n += $this->isIntegrationConnected($businessId, $key) ? 1 : 0;
        }

        return $n;
    }

    private function count(string $table, string $businessId, ?callable $scope = null): int
    {
        if (! $this->hasTable($table) || ! $this->hasColumn($table, 'business_id')) {
            return 0;
        }
        $q = DB::table($table)->where('business_id', $businessId);
        if ($this->hasColumn($table, 'deleted_at')) {
            $q->whereNull('deleted_at');
        }
        if ($scope) {
            $scope($q);
        }

        return (int) $q->count();
    }

    private function sumWhere(string $table, string $column, string $businessId, callable $scope): int
    {
        if (! $this->hasTable($table) || ! $this->hasColumn($table, 'business_id') || ! $this->hasColumn($table, $column)) {
            return 0;
        }
        $q = DB::table($table)->where('business_id', $businessId);
        if ($this->hasColumn($table, 'deleted_at')) {
            $q->whereNull('deleted_at');
        }
        $scope($q);

        return (int) $q->sum($column);
    }

    // ── Plan changes ─────────────────────────────────────────────────────────

    /**
     * What a switch to `$tier` would take away: standing counts above its limits (these block a
     * downgrade), connected channel types it doesn't include (block too) and features it lacks (warning).
     *
     * @return array{over_limits: list<array{key: string, label: string, used: int, limit: int}>, lost_features: list<array{key: string, label: string}>}
     */
    public function downgradeImpact(string $businessId, string $tier): array
    {
        $target = $this->planEntitlements($tier);
        $current = $this->resolve($businessId);
        $over = [];
        foreach (PlanCatalog::STANDING_LIMITS as $key) {
            $limit = $target['limits'][$key] ?? null;
            if ($limit === null) {
                continue;
            }
            $used = $this->safe(fn () => $this->usedFor($businessId, $key));
            if ($used > $limit) {
                $over[] = ['key' => $key, 'label' => PlanCatalog::label($key), 'used' => $used, 'limit' => (int) $limit];
            }
        }
        if ($this->hasTable('channel_connections')) {
            $types = DB::table('channel_connections')->where('business_id', $businessId)->where('status', 'connected')
                ->whereNotIn('type', $target['channel_types'])->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
            foreach ($types as $type => $n) {
                $over[] = ['key' => 'channel:'.$type, 'label' => PlanCatalog::label('channel:'.$type).' channels', 'used' => (int) $n, 'limit' => 0];
            }
        }
        $lost = [];
        foreach (PlanCatalog::FEATURE_KEYS as $key) {
            if (($current['features'][$key] ?? false) && ! ($target['features'][$key] ?? false)) {
                $lost[] = ['key' => $key, 'label' => PlanCatalog::label($key)];
            }
        }

        return ['over_limits' => $over, 'lost_features' => $lost];
    }

    private function sumMonthly(string $table, string $businessId, string $monthKey, string $column): int
    {
        if (! $this->hasTable($table) || ! $this->hasColumn($table, 'month_key') || ! $this->hasColumn($table, $column)) {
            return 0;
        }

        return (int) DB::table($table)->where('business_id', $businessId)->where('month_key', $monthKey)->sum($column);
    }

    private function hasTable(string $table): bool
    {
        return self::$tableCache[$table] ??= Schema::hasTable($table);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return self::$columnCache[$table.'.'.$column] ??= Schema::hasColumn($table, $column);
    }

    /** One broken metric must never blank the whole card. */
    private function safe(callable $fn): int
    {
        try {
            return (int) $fn();
        } catch (\Throwable $e) {
            Log::warning('[Usage] metric computation failed', ['error' => $e->getMessage()]);

            return 0;
        }
    }

    /** Test helper: schema caches survive between RefreshDatabase runs otherwise. */
    public static function flushSchemaCache(): void
    {
        self::$tableCache = [];
        self::$columnCache = [];
    }
}
