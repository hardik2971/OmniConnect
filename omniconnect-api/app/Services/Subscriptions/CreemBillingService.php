<?php

namespace App\Services\Subscriptions;

use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionWebhookEvent;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Billing our own customers through Creem (port of creem-billing.service + creem-billing-webhook.service).
 * Guards (billing details, no live subscription) stay in SubscriptionService.
 */
class CreemBillingService
{
    public const META_SUBSCRIPTION_ID = 'billing_subscription_id';

    public const META_BUSINESS_ID = 'waba_id';

    /** A scheduled cycle switch is applied within this lead of the paid period's end. */
    public const SWITCH_LEAD_SECONDS = 3600;

    public function __construct(private readonly CreemBillingClient $creem) {}

    private function productFor(SubscriptionPlan $plan, string $currency): array
    {
        return strtoupper($currency) === 'EUR'
            ? ['product_id' => $plan->creem_product_id_eur, 'amount' => $plan->amount_eur_cents]
            : ['product_id' => $plan->creem_product_id_usd, 'amount' => $plan->amount_usd_cents];
    }

    /** The product a held switch moves to: its scheduled tier (or the same tier) in `$cycle`. */
    private function cycleProduct(Subscription $subscription, string $cycle): ?array
    {
        $plan = SubscriptionPlan::findFor($subscription->scheduled_plan_name ?: $subscription->plan_name, $cycle);
        $productId = $plan ? $this->productFor($plan, $subscription->currency)['product_id'] : null;

        return $plan && $productId ? ['plan' => $plan, 'product_id' => $productId] : null;
    }

    /** Persist a CREATED row, then open a Creem checkout for it. */
    public function createSubscriptionRecord(string $businessId, string $planName, string $cycle, string $currency, int $quantity, ?string $notifyEmail, ?string $replacesId): array
    {
        if (! $this->creem->isConfigured()) {
            throw new BillingException('Creem billing is not configured', 501);
        }
        $plan = SubscriptionPlan::findFor($planName, $cycle);
        if (! $plan || ! $plan->is_active) {
            throw new BillingException("No active plan configured for {$planName} {$cycle}.");
        }
        ['product_id' => $productId, 'amount' => $price] = $this->productFor($plan, $currency);
        if (! $productId || ! $price) {
            throw new BillingException('This plan is not available in '.strtoupper($currency).' yet.');
        }

        $subscription = new Subscription([
            'plan_name' => $planName,
            'billing_cycle' => $cycle,
            'status' => 'created',
            'provider' => 'creem',
            'currency' => strtoupper($currency),
            'quantity' => $quantity,
            'total_count' => $plan->total_count ?: 12,
            'paid_count' => 0,
            'remaining_count' => $plan->total_count ?: 12,
            'replaces_subscription_id' => $replacesId,
        ]);
        $subscription->business_id = $businessId;
        $subscription->save();

        try {
            $checkout = $this->creem->createCheckout(array_filter([
                'product_id' => $productId,
                'request_id' => $subscription->id,
                'customer' => $notifyEmail ? ['email' => $notifyEmail] : null,
                'success_url' => rtrim((string) config('services.frontend_url'), '/').'/billing/callback',
                'metadata' => [self::META_SUBSCRIPTION_ID => $subscription->id, self::META_BUSINESS_ID => $businessId],
            ]), 'billing-checkout-'.$subscription->id);
            if (empty($checkout['checkout_url'])) {
                throw new BillingException('Creem returned no checkout URL.', 502);
            }
            $subscription->update(['creem_checkout_id' => $checkout['id'] ?? null, 'short_url' => $checkout['checkout_url']]);

            return [
                'subscription' => $subscription->fresh(),
                'short_url' => $checkout['checkout_url'],
                'checkout' => ['checkoutId' => $checkout['id'] ?? null, 'checkoutUrl' => $checkout['checkout_url']],
            ];
        } catch (\Throwable $e) {
            $subscription->forceDelete();
            throw $e;
        }
    }

    private static function idOf(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value) && ! empty($value['id'])) {
            return (string) $value['id'];
        }

        return null;
    }

    /** Fields that finish a scheduled switch Creem has already made. */
    private function finishedSwitchFields(Subscription $subscription, array $entity): array
    {
        $target = $subscription->scheduled_billing_cycle;
        $product = $target ? $this->cycleProduct($subscription, $target) : null;
        if (! $target || ! $product || self::idOf($entity['product'] ?? null) !== $product['product_id']) {
            return [];
        }

        return ['plan_name' => $product['plan']->plan_name, 'billing_cycle' => $target, 'total_count' => $product['plan']->total_count,
            'scheduled_billing_cycle' => null, 'scheduled_plan_name' => null];
    }

    /**
     * Move a paid Creem subscription to a higher tier now. Creem charges the prorated difference at
     * once (proration-charge-immediately); the new limits apply from this moment.
     */
    public function upgradeNow(Subscription $subscription, string $planName, string $cycle): Subscription
    {
        if (! $this->creem->isConfigured()) {
            throw new BillingException('Creem billing is not configured', 501);
        }
        if (! $subscription->creem_subscription_id) {
            throw new BillingException("Creem hasn't confirmed your current subscription yet. Try again in a few minutes.", 409);
        }
        $plan = SubscriptionPlan::findFor($planName, $cycle);
        ['product_id' => $productId, 'amount' => $price] = $plan ? $this->productFor($plan, $subscription->currency) : ['product_id' => null, 'amount' => null];
        if (! $plan || ! $plan->is_active || ! $productId || ! $price) {
            throw new BillingException('This plan is not available in '.strtoupper((string) $subscription->currency).' yet.', 422);
        }
        $entity = $this->creem->upgradeSubscription($subscription->creem_subscription_id, $productId, 'proration-charge-immediately');
        $subscription->update([
            'plan_name' => $planName, 'billing_cycle' => $cycle, 'total_count' => $plan->total_count,
            'scheduled_billing_cycle' => null, 'scheduled_plan_name' => null,
        ]);
        $this->activate($subscription, $entity);

        return $subscription->fresh();
    }

    /** Record a paid Creem subscription and activate our row (idempotent on transaction id). */
    public function activate(Subscription $subscription, array $entity): void
    {
        $customerId = self::idOf($entity['customer'] ?? null);
        $transaction = is_array($entity['last_transaction'] ?? null) ? $entity['last_transaction'] : null;
        $transactionId = $entity['last_transaction_id']
            ?? (is_string($entity['last_transaction'] ?? null) ? $entity['last_transaction'] : ($transaction['id'] ?? null));

        $fields = ['status' => 'active'] + $this->finishedSwitchFields($subscription, $entity);
        if (! empty($entity['id'])) {
            $fields['creem_subscription_id'] = $entity['id'];
        }
        if ($customerId) {
            $fields['creem_customer_id'] = $customerId;
        }
        if (! empty($entity['current_period_start_date'])) {
            $fields['current_start'] = Carbon::parse($entity['current_period_start_date']);
        }
        if (! empty($entity['current_period_end_date'])) {
            $fields['current_end'] = Carbon::parse($entity['current_period_end_date']);
            $fields['charge_at'] = $fields['current_end'];
        }
        $subscription->update($fields);

        app(SubscriptionService::class)->cancelReplacedSubscription($subscription);

        if (! $transactionId) {
            return;
        }
        $plan = SubscriptionPlan::findFor($subscription->plan_name, $subscription->billing_cycle);
        $amount = $transaction['amount_paid'] ?? $transaction['amount'] ?? ($plan ? $this->productFor($plan, $subscription->currency)['amount'] : null) ?? 0;
        $this->recordPayment($subscription, (string) $transactionId, (int) $amount);
    }

    private function recordPayment(Subscription $subscription, string $transactionId, int $amount): void
    {
        if (SubscriptionPayment::withoutGlobalScope('business')->where('creem_transaction_id', $transactionId)->exists()) {
            return;
        }
        try {
            $payment = new SubscriptionPayment([
                'subscription_id' => $subscription->id,
                'creem_transaction_id' => $transactionId,
                'amount' => $amount,
                'currency' => $subscription->currency,
                'status' => 'paid',
                'payment_date' => now(),
            ]);
            $payment->business_id = $subscription->business_id;
            $payment->save();
        } catch (UniqueConstraintViolationException) {
            // Lost a webhook/return race — already recorded.
        }
    }

    public function resolve(?string $requestId = null, ?string $subscriptionId = null, ?string $checkoutId = null, ?array $metadata = null): ?Subscription
    {
        $metaId = $metadata[self::META_SUBSCRIPTION_ID] ?? null;
        $ourId = $requestId ?: (is_string($metaId) ? $metaId : null);
        if ($ourId && Str::isUuid($ourId) && ($row = Subscription::system()->find($ourId))) {
            return $row;
        }
        if ($subscriptionId && ($row = Subscription::system()->where('creem_subscription_id', $subscriptionId)->first())) {
            return $row;
        }

        return $checkoutId ? Subscription::system()->where('creem_checkout_id', $checkoutId)->first() : null;
    }

    /** The checkout return. Creem's own record (fetched server-side) decides the outcome. */
    public function verifyAndRecord(string $businessId, array $params): Subscription
    {
        $subscription = $this->resolve($params['request_id'] ?? null, $params['subscription_id'] ?? null, $params['checkout_id'] ?? null);
        if (! $subscription || $subscription->business_id !== $businessId) {
            throw new BillingException('Subscription not found.', 404);
        }
        if (empty($params['subscription_id'])) {
            throw new BillingException('Creem returned no subscription to confirm.');
        }
        $entity = $this->creem->getSubscription($params['subscription_id']);
        if (! CreemBillingClient::isPaidStatus($entity['status'] ?? null)) {
            throw new BillingException('This subscription has not been paid for yet.');
        }
        $this->activate($subscription, $entity);

        return $subscription->fresh();
    }

    /** Apply a held cycle switch near the end of the paid period (scheduler). */
    public function applyScheduledSwitch(Subscription $subscription): void
    {
        $target = $subscription->scheduled_billing_cycle;
        if (! $target || ! $subscription->creem_subscription_id) {
            return;
        }
        $product = $this->cycleProduct($subscription, $target);
        if (! $product) {
            throw new BillingException("No {$target} product configured in {$subscription->currency}.");
        }
        $live = $this->creem->getSubscription($subscription->creem_subscription_id);
        if (! CreemBillingClient::isPaidStatus($live['status'] ?? null)) {
            return;
        }
        if (self::idOf($live['product'] ?? null) === $product['product_id']) {
            $this->activate($subscription, $live);

            return;
        }
        $periodEnd = ! empty($live['current_period_end_date']) ? Carbon::parse($live['current_period_end_date']) : null;
        if (! $periodEnd) {
            return;
        }
        if ($periodEnd->getTimestamp() - time() > self::SWITCH_LEAD_SECONDS) {
            $subscription->update(['current_end' => $periodEnd]);

            return;
        }

        $claimed = Subscription::system()->whereKey($subscription->id)->where('scheduled_billing_cycle', $target)
            ->update(['scheduled_billing_cycle' => null]);
        if (! $claimed) {
            return;
        }
        $recorded = false;
        try {
            $entity = $this->creem->upgradeSubscription($subscription->creem_subscription_id, $product['product_id'], 'proration-none');
            $subscription->refresh();
            $subscription->update(['plan_name' => $product['plan']->plan_name, 'billing_cycle' => $target, 'total_count' => $product['plan']->total_count,
                'scheduled_billing_cycle' => null, 'scheduled_plan_name' => null]);
            $recorded = true;
            $this->activate($subscription, $entity);
        } catch (\Throwable $e) {
            if (! $recorded) {
                Subscription::system()->whereKey($subscription->id)->update(['scheduled_billing_cycle' => $target]);
            }
            throw $e;
        }
    }

    public function cancel(Subscription $subscription, bool $atCycleEnd): Subscription
    {
        if ($subscription->creem_subscription_id) {
            $this->creem->cancelSubscription($subscription->creem_subscription_id, $atCycleEnd ? 'scheduled' : 'immediate');
        }
        $subscription->update($atCycleEnd
            ? ['cancel_at_cycle_end' => true]
            : ['status' => 'cancelled', 'cancel_at_cycle_end' => false]);

        return $subscription;
    }

    public function portalUrl(string $businessId): ?string
    {
        $subscription = Subscription::system()->where('business_id', $businessId)->where('provider', 'creem')
            ->whereNotNull('creem_customer_id')->orderByDesc('created_at')->first();
        if (! $subscription) {
            return null;
        }

        return $this->creem->createCustomerPortalLink($subscription->creem_customer_id)['customer_portal_link'] ?? null;
    }

    /** Handle one verified Creem delivery. Returns whether the event was ours. */
    public function processWebhook(array $body): bool
    {
        $eventType = $body['eventType'] ?? null;
        if (! $eventType) {
            return false;
        }
        $eventId = $body['id'] ?? null;
        if ($eventId && SubscriptionWebhookEvent::query()->where('provider', 'creem')->where('event_id', $eventId)->whereNotNull('processed_at')->exists()) {
            return true;
        }

        $object = is_array($body['object'] ?? null) ? $body['object'] : [];
        $subscription = $this->resolve(
            null,
            $object['id'] ?? self::idOf($object['subscription'] ?? null),
            $object['id'] ?? null,
            is_array($object['metadata'] ?? null) ? $object['metadata'] : null,
        );
        if (! $subscription || $subscription->provider !== 'creem') {
            return false;
        }

        switch ($eventType) {
            case 'subscription.active':
            case 'subscription.paid':
                $this->activate($subscription, $object);
                break;
            case 'subscription.trialing':
                $subscription->update(['status' => 'authenticated']);
                break;
            case 'subscription.past_due':
            case 'subscription.unpaid':
                $subscription->update(['status' => 'pending']);
                break;
            case 'subscription.paused':
                $subscription->update(['status' => 'paused']);
                break;
            case 'subscription.canceled':
                $subscription->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);
                break;
            case 'subscription.expired':
                $subscription->update(['status' => 'expired']);
                break;
            case 'subscription.scheduled_cancel':
                $subscription->update(['cancel_at_cycle_end' => true]);
                break;
            case 'subscription.update':
                $fields = [];
                if (! empty($object['current_period_start_date'])) {
                    $fields['current_start'] = Carbon::parse($object['current_period_start_date']);
                }
                if (! empty($object['current_period_end_date'])) {
                    $fields['current_end'] = $fields['charge_at'] = Carbon::parse($object['current_period_end_date']);
                }
                $fields && $subscription->update($fields);
                break;
            default:
                return false;
        }

        if ($eventId) {
            SubscriptionWebhookEvent::query()->updateOrCreate(
                ['provider' => 'creem', 'event_id' => (string) $eventId],
                ['event' => $eventType, 'processed_at' => now()]
            );
        }
        Log::info('[creem-billing-webhook] processed', ['event' => $eventType, 'subscription_id' => $subscription->id]);

        return true;
    }
}
