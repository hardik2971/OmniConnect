<?php

namespace App\Services\Subscriptions;

use App\Models\BillingDetail;
use App\Models\Business;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionWebhookEvent;
use App\Models\User;
use App\Services\Shopify\ShopifyPlanLookup;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Platform subscriptions (port of subscription.service + billing-provider.service).
 * Every method takes an explicit business id; rows are queried with Subscription::system()
 * + business_id so the same code serves requests, webhooks and schedulers.
 */
class SubscriptionService
{
    public function __construct(
        private readonly RazorpayBillingClient $razorpay,
        private readonly CreemBillingClient $creem,
    ) {}

    // ── Plans ─────────────────────────────────────────────────────────────────

    public function plans(): array
    {
        // Rows of a tier with no price (not on sale yet) are left out.
        return SubscriptionPlan::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('amount', '>', 0)->orWhere('amount_usd_cents', '>', 0)->orWhere('amount_eur_cents', '>', 0))
            ->orderBy('amount')->get([
                'plan_name', 'billing_cycle', 'amount', 'display_name', 'total_count', 'razorpay_plan_id',
                'amount_usd_cents', 'amount_eur_cents', 'creem_product_id_usd', 'creem_product_id_eur',
                'entitlements', 'feature_highlights',
            ])->toArray();
    }

    /** Is a plan row on sale in this currency: a price above zero AND the gateway's plan/product id? */
    public static function rowPurchasable(?SubscriptionPlan $plan, string $currency): bool
    {
        if (! $plan || ! $plan->is_active) {
            return false;
        }

        return match (strtoupper($currency)) {
            'INR' => (int) $plan->amount > 0 && (bool) $plan->razorpay_plan_id,
            'EUR' => (int) $plan->amount_eur_cents > 0 && (bool) $plan->creem_product_id_eur,
            default => (int) $plan->amount_usd_cents > 0 && (bool) $plan->creem_product_id_usd,
        };
    }

    /**
     * The plans page: every tier (cheapest first) with its limits, features and, per cycle and
     * currency, the price and whether it can be bought. A tier with no price is "contact us".
     */
    public function tiers(?string $businessId = null): array
    {
        $rows = SubscriptionPlan::query()->get()->groupBy('plan_name');
        $entitlements = app(EntitlementService::class);
        $out = [];
        foreach (array_keys(PlanCatalog::tiers()) as $rank => $name) {
            $config = PlanCatalog::tiers()[$name];
            $prices = [];
            $anyPrice = false;
            foreach (PlanCatalog::BILLING_CYCLES as $cycle) {
                $row = $rows->get($name)?->firstWhere('billing_cycle', $cycle);
                foreach (['INR' => 'amount', 'USD' => 'amount_usd_cents', 'EUR' => 'amount_eur_cents'] as $currency => $column) {
                    $amount = $row && (int) $row->{$column} > 0 && $row->is_active ? (int) $row->{$column} : null;
                    $anyPrice = $anyPrice || $amount !== null;
                    $prices[$cycle][$currency] = ['amount' => $amount, 'purchasable' => self::rowPurchasable($row, $currency)];
                }
            }
            $e = $entitlements->planEntitlements($name);
            $out[] = [
                'plan_name' => $name,
                'name' => PlanCatalog::tierName($name),
                'description' => (string) ($config['description'] ?? ''),
                'rank' => $rank + 1,
                'contact_only' => ! $anyPrice,
                'prices' => $prices,
                'limits' => $e['limits'],
                'features' => $e['features'],
                'channel_types' => $e['channel_types'],
                'highlights' => PlanCatalog::tierHighlights($name),
            ];
        }

        return [
            'tiers' => $out,
            'current_plan' => $businessId ? $entitlements->currentTier($businessId) : null,
            'contact_url' => config('plans.contact_url') ?: null,
            'labels' => ['limits' => PlanCatalog::LIMIT_LABELS, 'features' => PlanCatalog::FEATURE_LABELS, 'channels' => PlanCatalog::CHANNEL_LABELS],
        ];
    }

    // ── Provider resolution ──────────────────────────────────────────────────

    /** Razorpay in India, Creem elsewhere (only when Creem is configured). */
    public function providerFor(?string $billingCountry, ?string $whatsappNumber, ?string $ownerDialCode): string
    {
        if (! $this->creem->isConfigured()) {
            return 'razorpay';
        }
        if ($billingCountry) {
            return PlanCatalog::isIndia($billingCountry) ? 'razorpay' : 'creem';
        }
        $digits = preg_replace('/\D/', '', (string) $whatsappNumber);
        if ($digits !== '' && strlen($digits) > 10) {
            return str_starts_with($digits, PlanCatalog::INDIA_CALLING_CODE) ? 'razorpay' : 'creem';
        }
        $dial = preg_replace('/\D/', '', (string) $ownerDialCode);
        if ($dial !== '') {
            return $dial === PlanCatalog::INDIA_CALLING_CODE ? 'razorpay' : 'creem';
        }

        return 'razorpay';
    }

    public function resolveProvider(string $businessId): string
    {
        $business = Business::query()->find($businessId);
        $owner = $business?->owner_user_id ? User::query()->find($business->owner_user_id) : null;
        $billing = BillingDetail::withoutGlobalScope('business')->where('business_id', $businessId)->first();

        return $this->providerFor($billing?->country, $business?->phone_number, $owner?->country_code ?? null);
    }

    // ── Access / current ─────────────────────────────────────────────────────

    /** The live subscription billing now, and a switch scheduled to take over from it. */
    public function findLive(string $businessId): array
    {
        $live = Subscription::system()->where('business_id', $businessId)
            ->whereIn('status', PlanCatalog::LIVE_STATUSES)->orderByDesc('created_at')->get();
        $scheduled = $live->first(fn (Subscription $s) => $live->contains(fn (Subscription $o) => $o->id === $s->replaces_subscription_id));
        $current = $scheduled
            ? $live->firstWhere('id', $scheduled->replaces_subscription_id)
            : $live->first();

        return ['current' => $current, 'scheduled' => $scheduled];
    }

    private function isScheduledStart(Subscription $s): bool
    {
        return $s->current_start !== null && $s->current_start->isFuture();
    }

    public function accessStatus(string $businessId): array
    {
        $active = Subscription::system()->where('business_id', $businessId)
            ->whereIn('status', PlanCatalog::ACCESS_STATUSES)->orderByDesc('created_at')->first();
        ['current' => $current] = $this->findLive($businessId);
        $named = $active ? ($current ?? $active) : null;
        $plan = $named ? SubscriptionPlan::findFor($named->plan_name, $named->billing_cycle) : null;
        $trialEndsAt = Business::query()->find($businessId)?->trial_ends_at;
        $withinTrial = $trialEndsAt !== null && $trialEndsAt->isFuture();
        $daysLeft = $trialEndsAt ? max(0, (int) ceil((($trialEndsAt->getTimestamp() - time()) / 86400))) : 0;

        return [
            'has_access' => (bool) $active || $withinTrial,
            'status' => $active ? 'subscribed' : ($withinTrial ? 'trial' : 'expired'),
            'is_trial' => ! $active && $withinTrial,
            'trial_ends_at' => $trialEndsAt?->toIso8601String(),
            'trial_days_left' => $daysLeft,
            'has_active_subscription' => (bool) $active,
            'shopify_automations_active' => $this->shopifyAutomationsActive($businessId),
            'plan_name' => $named?->plan_name,
            'plan_display_name' => $plan?->display_name,
            // The tier whose limits apply now (a trial gets Pro's).
            'tier' => $named ? (PlanCatalog::isTier($named->plan_name) ? $named->plan_name : PlanCatalog::DEFAULT_TIER) : ($withinTrial ? PlanCatalog::DEFAULT_TIER : null),
            'tier_name' => $named ? PlanCatalog::tierName(PlanCatalog::isTier($named->plan_name) ? $named->plan_name : PlanCatalog::DEFAULT_TIER) : ($withinTrial ? PlanCatalog::tierName(PlanCatalog::DEFAULT_TIER) : null),
        ];
    }

    private function shopifyAutomationsActive(string $businessId): bool
    {
        $service = 'App\\Services\\Shopify\\ShopifyAddonService';
        try {
            if (class_exists($service) && method_exists($service, 'hasAutomationsAccess')) {
                return (bool) app($service)->hasAutomationsAccess($businessId);
            }
            if (class_exists(ShopifyPlanLookup::class)) {
                return ShopifyPlanLookup::hasActiveShopifyPlan($businessId);
            }
        } catch (\Throwable) {
        }

        return false;
    }

    public function current(string $businessId): ?array
    {
        ['current' => $current, 'scheduled' => $scheduled] = $this->findLive($businessId);
        if ($current?->provider === 'shopify') {
            app(ShopifyBillingService::class)->refreshPeriod($current);
            $current->refresh();
        }
        if (! $current) {
            return null;
        }
        $pending = Subscription::system()->where('business_id', $businessId)->where('status', 'created')
            ->where('replaces_subscription_id', $current->id)->orderByDesc('created_at')->first();

        $result = $current->toArray();
        $result['payments'] = $current->payments()->orderByDesc('created_at')->limit(5)->get()->toArray();
        $result['pending_change'] = $pending ? [
            'id' => $pending->id,
            'plan_name' => $pending->plan_name,
            'billing_cycle' => $pending->billing_cycle,
            'provider' => $pending->provider,
            'razorpay_subscription_id' => $pending->razorpay_subscription_id,
            'short_url' => $pending->short_url,
            'created_at' => $pending->created_at?->toIso8601String(),
        ] : null;
        $result['scheduled_change'] = $scheduled
            ? ['id' => $scheduled->id, 'plan_name' => $scheduled->plan_name, 'billing_cycle' => $scheduled->billing_cycle, 'starts_at' => ($scheduled->current_start ?? $current->current_end)?->toIso8601String()]
            : ($current->scheduled_billing_cycle
                ? ['id' => $current->id, 'plan_name' => $current->scheduled_plan_name ?: $current->plan_name, 'billing_cycle' => $current->scheduled_billing_cycle, 'starts_at' => $current->current_end?->toIso8601String()]
                : null);

        return $result;
    }

    // ── Create / change / cancel ─────────────────────────────────────────────

    /** Cancel every unpaid CREATED row (abandoned checkouts); gateway errors are logged only. */
    public function supersedePending(string $businessId): void
    {
        $pending = Subscription::system()->where('business_id', $businessId)->where('status', 'created')->get();
        foreach ($pending as $sub) {
            if ($sub->razorpay_subscription_id && $this->razorpay->isConfigured()) {
                try {
                    $this->razorpay->cancelSubscription($sub->razorpay_subscription_id, false);
                } catch (\Throwable $e) {
                    Log::warning('[Subscription] Failed to cancel abandoned subscription.', ['subscription_id' => $sub->id, 'error' => $e->getMessage()]);
                }
            }
            $sub->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false, 'short_url' => null]);
        }
    }

    private function assertBillingDetails(string $businessId): void
    {
        if (! BillingDetail::withoutGlobalScope('business')->where('business_id', $businessId)->exists()) {
            throw new BillingException('Billing details required. Please add your billing information before subscribing.');
        }
    }

    private function createRazorpayRecord(string $businessId, string $planName, string $cycle, int $quantity, ?string $notifyEmail, ?string $notifyPhone, ?string $replacesId, ?CarbonInterface $startsAt = null): array
    {
        if (! $this->razorpay->isConfigured()) {
            throw new BillingException('Razorpay is not configured', 501);
        }
        $plan = SubscriptionPlan::findFor($planName, $cycle);
        if (! $plan || ! $plan->is_active) {
            throw new BillingException("No active plan configured for {$planName} {$cycle}");
        }
        if (! $plan->razorpay_plan_id) {
            throw new BillingException('This plan is not available for Razorpay checkout yet.', 501);
        }
        if ((int) $plan->amount <= 0) {
            // No price set: never sell a tier for nothing.
            throw new BillingException($this->notOnSaleMessage($planName), 422);
        }

        $payload = [
            'plan_id' => $plan->razorpay_plan_id,
            'total_count' => $plan->total_count ?: 12,
            'quantity' => $quantity,
            'notify_info' => ['notify_phone' => $notifyPhone ?? '', 'notify_email' => $notifyEmail ?? ''],
            'notes' => ['business_id' => $businessId],
        ];
        if ($startsAt) {
            $payload['start_at'] = $startsAt->getTimestamp();
        }
        $rzp = $this->razorpay->createSubscription($payload);

        $subscription = new Subscription([
            'plan_name' => $planName,
            'billing_cycle' => $cycle,
            'status' => 'created',
            'provider' => 'razorpay',
            'currency' => 'INR',
            'razorpay_subscription_id' => $rzp['id'] ?? null,
            'razorpay_plan_id' => $plan->razorpay_plan_id,
            'short_url' => $rzp['short_url'] ?? null,
            'quantity' => $quantity,
            'total_count' => (int) ($rzp['total_count'] ?? $plan->total_count),
            'paid_count' => (int) ($rzp['paid_count'] ?? 0),
            'remaining_count' => (int) ($rzp['remaining_count'] ?? $plan->total_count),
            'replaces_subscription_id' => $replacesId,
            'current_start' => $startsAt,
        ]);
        $subscription->business_id = $businessId;
        $subscription->save();

        return ['subscription' => $subscription->fresh(), 'short_url' => $rzp['short_url'] ?? null, 'razorpay_key_id' => $this->razorpay->keyId()];
    }

    private function notOnSaleMessage(string $planName): string
    {
        return 'The '.PlanCatalog::tierName($planName)." plan isn't on sale yet. Contact us to get it.";
    }

    public function create(string $businessId, string $planName, string $cycle, int $quantity = 1, ?string $notifyEmail = null, ?string $notifyPhone = null, ?string $currency = null): array
    {
        $provider = $this->resolveProvider($businessId);
        $this->assertBillingDetails($businessId);

        $live = Subscription::system()->where('business_id', $businessId)->whereIn('status', PlanCatalog::LIVE_STATUSES)->exists();
        if ($live) {
            throw new BillingException('An active subscription already exists. Use upgrade or switch instead.');
        }
        if ($provider === 'razorpay' && ! $this->razorpay->isConfigured()) {
            throw new BillingException('Razorpay is not configured', 501);
        }
        $this->supersedePending($businessId);

        if ($provider === 'creem') {
            return app(CreemBillingService::class)->createSubscriptionRecord($businessId, $planName, $cycle, $currency ?: 'USD', $quantity, $notifyEmail, null);
        }

        return $this->createRazorpayRecord($businessId, $planName, $cycle, $quantity, $notifyEmail, $notifyPhone, null);
    }

    /** When the live Razorpay subscription's paid period ends (read live from Razorpay). */
    private function razorpayPaidThrough(Subscription $subscription): CarbonInterface
    {
        $endsAt = null;
        if ($subscription->razorpay_subscription_id) {
            $live = $this->razorpay->fetchSubscription($subscription->razorpay_subscription_id);
            $endsAt = $live['current_end'] ?? $live['charge_at'] ?? null;
        }
        if (! $endsAt || $endsAt <= time()) {
            throw new BillingException("Couldn't find when your current billing period ends, so the switch wasn't scheduled.");
        }

        return Carbon::createFromTimestamp((int) $endsAt);
    }

    public function change(string $businessId, string $planName, string $cycle, int $quantity = 1, ?string $notifyEmail = null, ?string $notifyPhone = null, ?string $currency = null): array
    {
        ['current' => $current, 'scheduled' => $scheduled] = $this->findLive($businessId);
        if (! $current) {
            $this->supersedePending($businessId);

            return $this->create($businessId, $planName, $cycle, $quantity, $notifyEmail, $notifyPhone, $currency);
        }
        $isShopify = $current->provider === 'shopify';
        if (! $isShopify) {
            $this->assertBillingDetails($businessId);
        }
        if ($current->plan_name === $planName && $current->billing_cycle === $cycle) {
            throw new BillingException('You are already on this plan.');
        }
        if ($scheduled || $current->scheduled_billing_cycle) {
            throw new BillingException('A plan switch is already scheduled. It takes effect when your current billing period ends.');
        }
        if ($current->cancel_at_cycle_end && ! $isShopify) {
            throw new BillingException('Your plan is cancelled and stays active until its billing period ends. You can choose a new plan after that.');
        }
        if (! $isShopify && $current->billing_cycle === 'annual' && $cycle === 'monthly') {
            throw new BillingException("Switching from yearly to monthly isn't available. Cancel your plan — it stays active until the year ends — then choose Monthly.");
        }
        if ($currency && strtoupper($currency) !== strtoupper($current->currency)) {
            throw new BillingException("The currency of an active plan can't be changed.");
        }
        if ($isShopify) {
            throw new BillingException('Change your Shopify-billed plan from the Shopify app in your store admin.');
        }
        $direction = self::direction($current->plan_name, $planName);
        $this->assertCanMoveTo($businessId, $planName, $cycle, (string) $current->currency, $direction);

        if ($current->provider === 'creem') {
            if ($direction === 'upgrade') {
                // Creem charges the prorated difference now and the higher limits apply at once.
                $subscription = app(CreemBillingService::class)->upgradeNow($current, $planName, $cycle);

                return ['subscription' => $subscription, 'short_url' => null, 'effective' => 'now', 'starts_at' => now()->toIso8601String()];
            }
            $current->update(['scheduled_billing_cycle' => $cycle, 'scheduled_plan_name' => $planName === $current->plan_name ? null : $planName]);

            return ['subscription' => $current->fresh(), 'short_url' => null, 'effective' => 'next_cycle', 'starts_at' => $current->current_end?->toIso8601String()];
        }

        // Razorpay: a new subscription that starts when the paid period ends (no proration, as before).
        $this->supersedePending($businessId);
        $startsAt = $this->razorpayPaidThrough($current);

        return $this->createRazorpayRecord($businessId, $planName, $cycle, $quantity, $notifyEmail, $notifyPhone, $current->id, $startsAt)
            + ['effective' => 'next_cycle', 'starts_at' => $startsAt->toIso8601String()];
    }

    /** upgrade | downgrade | same (tier rank only; a cycle switch on the same tier is "same"). */
    public static function direction(?string $from, string $to): string
    {
        $a = PlanCatalog::rank(PlanCatalog::isTier($from) ? $from : PlanCatalog::DEFAULT_TIER);
        $b = PlanCatalog::rank($to);

        return $b > $a ? 'upgrade' : ($b < $a ? 'downgrade' : 'same');
    }

    /**
     * The target must be on sale in the subscription's currency, and a downgrade must fit: counts
     * above the smaller tier's limits (or channels it doesn't include) are named and refused.
     */
    private function assertCanMoveTo(string $businessId, string $planName, string $cycle, string $currency, string $direction): void
    {
        // A cycle switch on the same tier keeps its earlier checks (made when the switch is applied).
        if ($direction !== 'same' && ! self::rowPurchasable(SubscriptionPlan::findFor($planName, $cycle), $currency ?: 'INR')) {
            throw new BillingException($this->notOnSaleMessage($planName), 422);
        }
        if ($direction !== 'downgrade') {
            return;
        }
        $impact = app(EntitlementService::class)->downgradeImpact($businessId, $planName);
        if ($impact['over_limits']) {
            $items = implode('; ', array_map(fn ($o) => $o['label'].': '.number_format($o['used']).' in use, '.number_format($o['limit']).' allowed', $impact['over_limits']));
            throw new BillingException('Your workspace uses more than the '.PlanCatalog::tierName($planName).' plan allows ('.$items.'). Remove the extra ones, then switch.', 422,
                ['code' => 'DOWNGRADE_OVER_LIMITS', 'over_limits' => $impact['over_limits'], 'lost_features' => $impact['lost_features']]);
        }
    }

    /**
     * What switching to ($planName, $cycle) would do, without doing it: direction, when it takes
     * effect, what is over the target's limits (blocks a downgrade) and which features would go.
     */
    public function changePreview(string $businessId, string $planName, string $cycle): array
    {
        ['current' => $current] = $this->findLive($businessId);
        $from = $current?->plan_name;
        $direction = $current ? self::direction($from, $planName) : 'new';
        $impact = app(EntitlementService::class)->downgradeImpact($businessId, $planName);
        if ($direction !== 'downgrade') {
            $impact['over_limits'] = $direction === 'new' ? $impact['over_limits'] : [];
        }
        $currency = $current?->currency ?: null;
        $effective = ! $current ? 'now' : ($current->provider === 'creem' && $direction === 'upgrade' ? 'now' : 'next_cycle');

        return [
            'from_plan' => $from,
            'to_plan' => $planName,
            'billing_cycle' => $cycle,
            'direction' => $direction,
            'effective' => $effective,
            'starts_at' => $effective === 'now' ? null : $current?->current_end?->toIso8601String(),
            'prorated' => $effective === 'now' && $current !== null,
            'purchasable' => $currency ? self::rowPurchasable(SubscriptionPlan::findFor($planName, $cycle), $currency) : null,
            'over_limits' => $impact['over_limits'],
            'lost_features' => $direction === 'upgrade' ? [] : $impact['lost_features'],
            'blocked' => $direction === 'downgrade' && $impact['over_limits'] !== [],
        ];
    }

    public function cancelPendingChange(string $businessId): void
    {
        $this->supersedePending($businessId);
    }

    /** Set the plan a scheduled switch replaces to end with its paid period. */
    private function endReplacedAtCycleEnd(Subscription $new): void
    {
        if (! $new->replaces_subscription_id) {
            return;
        }
        $old = Subscription::system()->find($new->replaces_subscription_id);
        if (! $old || $old->cancel_at_cycle_end || ! in_array($old->status, PlanCatalog::LIVE_STATUSES, true)) {
            return;
        }
        if ($old->razorpay_subscription_id) {
            try {
                $this->razorpay->cancelSubscription($old->razorpay_subscription_id, true);
            } catch (\Throwable $e) {
                Log::warning('[Subscription] Failed to schedule the end of a replaced subscription.', ['subscription_id' => $old->id, 'error' => $e->getMessage()]);

                return;
            }
        }
        $old->update(['cancel_at_cycle_end' => true]);
    }

    /** Cancel the subscription `$new` replaces, once the new one is active. Idempotent, best-effort. */
    public function cancelReplacedSubscription(Subscription $new): void
    {
        if (! $new->replaces_subscription_id) {
            return;
        }
        $old = Subscription::system()->find($new->replaces_subscription_id);
        if (! $old || $old->status === 'cancelled') {
            return;
        }
        try {
            if ($old->provider === 'creem') {
                app(CreemBillingService::class)->cancel($old, false);
            } elseif ($old->provider === 'razorpay' && $old->razorpay_subscription_id && ! $old->cancel_at_cycle_end && $this->razorpay->isConfigured()) {
                $this->razorpay->cancelSubscription($old->razorpay_subscription_id, false);
            }
        } catch (\Throwable $e) {
            Log::warning('[Subscription] Failed to cancel replaced subscription.', ['subscription_id' => $old->id, 'error' => $e->getMessage()]);
        }
        $old->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);
    }

    public function cancel(string $businessId, bool $atCycleEnd = true): Subscription
    {
        ['current' => $current, 'scheduled' => $scheduled] = $this->findLive($businessId);
        $subscription = $current && in_array($current->status, PlanCatalog::ACCESS_STATUSES, true) ? $current : null;
        if (! $subscription) {
            throw new BillingException('No active subscription found to cancel.', 404);
        }

        if ($scheduled?->razorpay_subscription_id) {
            $this->razorpay->cancelSubscription($scheduled->razorpay_subscription_id, false);
            $scheduled->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);
        }
        if ($atCycleEnd && $subscription->cancel_at_cycle_end) {
            return $subscription->refresh();
        }
        if ($subscription->provider === 'creem') {
            app(CreemBillingService::class)->cancel($subscription, $atCycleEnd);
            if ($subscription->scheduled_billing_cycle || $subscription->scheduled_plan_name) {
                $subscription->update(['scheduled_billing_cycle' => null, 'scheduled_plan_name' => null]);
            }

            return $subscription->refresh();
        }
        if ($subscription->provider === 'shopify') {
            return app(ShopifyBillingService::class)->cancel($subscription, $atCycleEnd)->refresh();
        }
        if (! $subscription->razorpay_subscription_id) {
            throw new BillingException('Subscription has no Razorpay ID.');
        }
        $this->razorpay->cancelSubscription($subscription->razorpay_subscription_id, $atCycleEnd);
        $subscription->update($atCycleEnd
            ? ['cancel_at_cycle_end' => true]
            : ['status' => 'cancelled', 'cancel_at_cycle_end' => false]);

        return $subscription->refresh();
    }

    // ── Payments ──────────────────────────────────────────────────────────────

    /**
     * @param  array{search?: ?string, status?: ?string}  $filters  search matches the invoice number
     *                                                              (INV-YYYYMM-ABC123), a gateway payment id or the plan name
     */
    public function payments(string $businessId, int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        $q = SubscriptionPayment::withoutGlobalScope('business')->where('business_id', $businessId);
        if (! empty($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(function ($w) use ($term, $like, $businessId) {
                $w->where('razorpay_payment_id', 'like', $like)->orWhere('creem_transaction_id', 'like', $like)
                    ->orWhereIn('subscription_id', Subscription::system()->withTrashed()->where('business_id', $businessId)
                        ->where('plan_name', 'like', $like)->select('id'));
                // The invoice number ends with the first six characters of the payment id.
                if (preg_match('/^(?:INV-?)?(?:\d{6}-?)?([0-9a-f]{3,6})$/i', $term, $m)) {
                    $w->orWhere('id', 'like', strtolower($m[1]).'%');
                }
            });
        }

        return $q->orderByDesc('created_at')->paginate($perPage);
    }

    public function findPayment(string $businessId, string $paymentId): ?SubscriptionPayment
    {
        if (! Str::isUuid($paymentId)) {
            return null;
        }

        return SubscriptionPayment::withoutGlobalScope('business')->where('business_id', $businessId)->find($paymentId);
    }

    public function invoiceUrl(string $businessId, string $paymentId): ?string
    {
        $payment = $this->findPayment($businessId, $paymentId);
        if (! $payment || ! $this->razorpay->isConfigured()) {
            return null;
        }
        $invoiceId = $payment->razorpay_invoice_id;
        if (! $invoiceId && $payment->razorpay_payment_id) {
            try {
                $invoiceId = $this->razorpay->fetchPayment($payment->razorpay_payment_id)['invoice_id'] ?? null;
                if ($invoiceId) {
                    $payment->update(['razorpay_invoice_id' => $invoiceId]);
                }
            } catch (\Throwable) {
            }
        }
        if (! $invoiceId) {
            return null;
        }
        try {
            return $this->razorpay->fetchInvoice($invoiceId)['short_url'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Payment method on file, live from Razorpay (type from the subscription, details from the latest charge). */
    public function paymentMethod(string $businessId): ?array
    {
        if (! $this->razorpay->isConfigured()) {
            return null;
        }
        ['current' => $current] = $this->findLive($businessId);
        $liveMethod = null;
        if ($current?->razorpay_subscription_id) {
            try {
                $liveMethod = $this->razorpay->fetchSubscription($current->razorpay_subscription_id)['payment_method'] ?? null;
            } catch (\Throwable) {
            }
        }
        $payment = SubscriptionPayment::withoutGlobalScope('business')->where('business_id', $businessId)
            ->where('status', 'paid')->whereNotNull('razorpay_payment_id')
            ->orderByDesc('payment_date')->orderByDesc('created_at')->first();
        $details = null;
        if ($payment) {
            try {
                $rzp = $this->razorpay->fetchPayment($payment->razorpay_payment_id);
                $details = ['method' => $rzp['method'] ?? null];
                if ($details['method'] === 'card') {
                    try {
                        $card = $this->razorpay->fetchCardDetails($payment->razorpay_payment_id);
                        $details['card'] = ['network' => $card['network'] ?? null, 'last4' => $card['last4'] ?? null, 'type' => $card['type'] ?? null];
                    } catch (\Throwable) {
                    }
                } elseif ($details['method'] === 'upi') {
                    $details['upi'] = ['vpa' => $rzp['vpa'] ?? ($rzp['upi']['vpa'] ?? null)];
                } elseif ($details['method'] === 'netbanking') {
                    $details['bank'] = $rzp['bank'] ?? null;
                } elseif ($details['method'] === 'wallet') {
                    $details['wallet'] = $rzp['wallet'] ?? null;
                }
            } catch (\Throwable) {
            }
        }
        if (! $liveMethod && ! $details) {
            return null;
        }
        $method = $liveMethod ?? $details['method'] ?? null;
        $result = ['method' => $method];
        if ($details && $details['method'] === $method) {
            $result += array_filter(Arr::except($details, ['method']), fn ($v) => $v !== null);
        }

        return $result;
    }

    // ── Checkout return (Razorpay) ───────────────────────────────────────────

    /**
     * Verify a Razorpay checkout return. Subscriptions: HMAC(`payment_id|subscription_id`).
     * Orders: HMAC(`order_id|payment_id`). Returns null on a bad signature.
     */
    public function verifyPayment(array $input): ?array
    {
        $paymentId = (string) ($input['razorpay_payment_id'] ?? '');
        $signature = (string) ($input['razorpay_signature'] ?? '');
        $subscriptionId = $input['razorpay_subscription_id'] ?? null;
        $orderId = $input['razorpay_order_id'] ?? null;

        $valid = $subscriptionId
            ? $this->razorpay->verifyCheckoutSignature($paymentId, (string) $subscriptionId, $signature)
            : ($orderId ? $this->razorpay->verifyCheckoutSignature((string) $orderId, $paymentId, $signature) : false);
        if (! $valid) {
            return null;
        }

        $subscription = $subscriptionId
            ? Subscription::system()->where('razorpay_subscription_id', $subscriptionId)->first()
            : null;
        if (! $subscription && $orderId) {
            $payment = SubscriptionPayment::withoutGlobalScope('business')->where('razorpay_order_id', $orderId)->first();
            $subscription = $payment?->subscription;
        }
        $inProgress = in_array($subscription?->status, ['created', 'authenticated'], true);

        if ($subscription && $this->isScheduledStart($subscription)) {
            if ($inProgress) {
                if ($subscription->status === 'created') {
                    $subscription->update(['status' => 'authenticated']);
                }
                $this->endReplacedAtCycleEnd($subscription);
            }

            return ['starts_at' => $subscription->current_start?->toIso8601String()];
        }

        if ($subscription && $inProgress) {
            $amount = 0;
            $currency = 'INR';
            try {
                $rzp = $this->razorpay->fetchPayment($paymentId);
                $amount = (int) ($rzp['amount'] ?? 0);
                $currency = $rzp['currency'] ?? 'INR';
            } catch (\Throwable) {
            }
            $this->recordRazorpayPayment($subscription, [
                'id' => $paymentId, 'amount' => $amount, 'currency' => $currency, 'order_id' => $orderId,
            ], 'paid', now());
            $subscription->update(['status' => 'active']);
            $this->cancelReplacedSubscription($subscription);
        }

        return ['starts_at' => null];
    }

    private function recordRazorpayPayment(Subscription $subscription, array $payment, string $status, CarbonInterface $date, ?string $failure = null): void
    {
        $existing = SubscriptionPayment::withoutGlobalScope('business')->where('razorpay_payment_id', $payment['id'])->first();
        if ($existing) {
            return;
        }
        try {
            $row = new SubscriptionPayment([
                'subscription_id' => $subscription->id,
                'razorpay_payment_id' => $payment['id'],
                'razorpay_invoice_id' => $payment['invoice_id'] ?? null,
                'razorpay_order_id' => $payment['order_id'] ?? null,
                'amount' => (int) ($payment['amount'] ?? 0),
                'currency' => $payment['currency'] ?? 'INR',
                'status' => $status,
                'failure_reason' => $failure ? mb_substr($failure, 0, 512) : null,
                'payment_date' => $date,
            ]);
            $row->business_id = $subscription->business_id;
            $row->save();
        } catch (UniqueConstraintViolationException) {
        }
    }

    // ── Razorpay webhook ─────────────────────────────────────────────────────

    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
    {
        return $this->razorpay->verifyWebhookSignature($rawBody, $signature);
    }

    /**
     * Apply one verified Razorpay event. Idempotent: an event id (X-Razorpay-Event-Id) is
     * processed once; payments are keyed on razorpay_payment_id; status moves are guarded.
     * Returns false when the event was a duplicate.
     */
    public function handleWebhookEvent(string $event, array $payload, ?string $eventId = null): bool
    {
        if ($eventId) {
            $seen = SubscriptionWebhookEvent::query()->where('provider', 'razorpay')->where('event_id', $eventId)->whereNotNull('processed_at')->exists();
            if ($seen) {
                return false;
            }
        }

        DB::transaction(function () use ($event, $payload) {
            $this->applyWebhookEvent($event, $payload);
        });

        if ($eventId) {
            SubscriptionWebhookEvent::query()->updateOrCreate(
                ['provider' => 'razorpay', 'event_id' => $eventId],
                ['event' => mb_substr($event, 0, 64), 'processed_at' => now()]
            );
        }

        return true;
    }

    private static function ts(mixed $value): ?CarbonInterface
    {
        return $value ? Carbon::createFromTimestamp((int) $value) : null;
    }

    private function applyWebhookEvent(string $event, array $payload): void
    {
        $rzpSub = $payload['subscription']['entity'] ?? null;
        $rzpPayment = $payload['payment']['entity'] ?? null;
        $subId = $rzpSub['id'] ?? null;
        $subscription = $subId ? Subscription::system()->where('razorpay_subscription_id', $subId)->first() : null;
        if (! $subscription) {
            return;
        }

        switch ($event) {
            case 'subscription.authenticated':
                if ($subscription->status === 'created') {
                    $subscription->update(['status' => 'authenticated']);
                }
                if ($subscription->status === 'authenticated' && $this->isScheduledStart($subscription)) {
                    $this->endReplacedAtCycleEnd($subscription);
                }
                break;

            case 'subscription.activated':
                $subscription->update([
                    'status' => 'active',
                    'current_start' => self::ts($rzpSub['current_start'] ?? null),
                    'current_end' => self::ts($rzpSub['current_end'] ?? null),
                    'charge_at' => self::ts($rzpSub['charge_at'] ?? null),
                    'paid_count' => (int) ($rzpSub['paid_count'] ?? 0),
                    'remaining_count' => (int) ($rzpSub['remaining_count'] ?? 0),
                ]);
                $this->cancelReplacedSubscription($subscription);
                break;

            case 'subscription.charged':
                $subscription->update(array_filter([
                    'status' => 'active',
                    'current_start' => self::ts($rzpSub['current_start'] ?? null),
                    'current_end' => self::ts($rzpSub['current_end'] ?? null),
                    'charge_at' => self::ts($rzpSub['charge_at'] ?? null),
                    'paid_count' => isset($rzpSub['paid_count']) ? (int) $rzpSub['paid_count'] : null,
                    'remaining_count' => isset($rzpSub['remaining_count']) ? (int) $rzpSub['remaining_count'] : null,
                ], fn ($v) => $v !== null));
                if (! empty($rzpPayment['id'])) {
                    $this->recordRazorpayPayment($subscription, $rzpPayment, 'paid', self::ts($rzpPayment['created_at'] ?? null) ?? now());
                }
                break;

            case 'subscription.pending':
                $subscription->update(['status' => 'pending']);
                break;

            case 'subscription.halted':
                $subscription->update(['status' => 'halted']);
                break;

            case 'subscription.paused':
                $subscription->update(['status' => 'paused']);
                break;

            case 'subscription.resumed':
                $subscription->update(['status' => 'active']);
                break;

            case 'subscription.cancelled':
                $subscription->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);
                break;

            case 'subscription.completed':
                $subscription->update(['status' => 'completed']);
                break;

            case 'payment.failed':
                if (! empty($rzpPayment['id'])) {
                    $this->recordRazorpayPayment($subscription, $rzpPayment, 'failed', now(), $rzpPayment['error_description'] ?? null);
                }
                break;
        }
    }
}
