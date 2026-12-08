<?php

namespace App\Services\Subscriptions;

use App\Models\Subscription;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Platform plans billed as a Shopify app subscription — the verification / sync side only
 * (port of the verify / sync / cancel parts of shopify-billing.service + shopify-billing-scheduler).
 * Store connections belong to the Shopify connector (App\Models\ShopifyConnection, C2); read-only here.
 */
class ShopifyBillingService
{
    public const APP_SUBSCRIPTION_QUERY = 'query appSubscription($id: ID!) { node(id: $id) { ... on AppSubscription { id status currentPeriodEnd trialDays createdAt } } }';

    public const APP_SUBSCRIPTION_CANCEL = 'mutation appSubscriptionCancel($id: ID!) { appSubscriptionCancel(id: $id, prorate: true) { appSubscription { id status } userErrors { field message } } }';

    /** Cancel "at period end" is sent to Shopify within this lead of the renewal. */
    public const CANCEL_LEAD_SECONDS = 3600;

    private const STATUS_FROM_SHOPIFY = [
        'ACTIVE' => 'active',
        'FROZEN' => 'halted',
        'CANCELLED' => 'cancelled',
        'DECLINED' => 'cancelled',
        'EXPIRED' => 'cancelled',
    ];

    public static function connectionClass(): ?string
    {
        return class_exists(\App\Models\ShopifyConnection::class) ? \App\Models\ShopifyConnection::class : null;
    }

    private function accessToken(string $businessId, string $shop): string
    {
        $class = self::connectionClass();
        if (! $class) {
            throw new BillingException('Shopify billing is not available.', 501);
        }
        $connection = $class::withoutGlobalScope('business')->where('business_id', $businessId)->where('shop_domain', $shop)->first();
        $token = $connection?->access_token_encrypted;
        if (! $token) {
            throw new BillingException("{$shop} is no longer connected, so its Shopify billing can't be reached from here. Reconnect the store, or manage the charge in Shopify admin → Settings → Billing.");
        }

        return $token;
    }

    private function graphql(string $shop, string $token, string $query, array $variables = []): array
    {
        $version = config('services.shopify.api_version') ?: '2025-07';
        $response = Http::withHeaders(['X-Shopify-Access-Token' => $token])->acceptJson()->asJson()
            ->timeout(20)->connectTimeout(10)
            ->post("https://{$shop}/admin/api/{$version}/graphql.json", ['query' => $query, 'variables' => (object) $variables]);
        if (! $response->successful()) {
            throw new BillingException('Shopify GraphQL request failed ('.$response->status().')', in_array($response->status(), [401, 404], true) ? $response->status() : 502);
        }

        return $response->json() ?? [];
    }

    private function applyStatus(Subscription $subscription, string $shopifyStatus, ?string $periodEnd, bool $authoritative): void
    {
        $next = self::STATUS_FROM_SHOPIFY[$shopifyStatus] ?? null;
        if (! $next) {
            return;
        }
        if (! $authoritative && in_array($subscription->status, PlanCatalog::TERMINAL_STATUSES, true) && ! in_array($next, PlanCatalog::TERMINAL_STATUSES, true)) {
            return;
        }
        if ($next === 'active') {
            $fields = ['status' => 'active'];
            if (! $subscription->current_start) {
                $fields['current_start'] = now();
            }
            if ($periodEnd) {
                $fields['current_end'] = $fields['charge_at'] = \Carbon\Carbon::parse($periodEnd);
            }
            $subscription->update($fields);
            app(SubscriptionService::class)->cancelReplacedSubscription($subscription);

            return;
        }
        $subscription->update(['status' => $next] + ($next === 'cancelled' ? ['cancel_at_cycle_end' => false] : []));
    }

    /** Read the charge from Shopify and mirror it onto our row. */
    public function sync(Subscription $subscription): Subscription
    {
        $chargeId = $subscription->shopify_subscription_id;
        $shop = $subscription->shopify_shop_domain;
        if (! $chargeId || ! $shop) {
            return $subscription;
        }
        $token = $this->accessToken($subscription->business_id, $shop);
        $json = $this->graphql($shop, $token, self::APP_SUBSCRIPTION_QUERY, ['id' => $chargeId]);
        $node = $json['data']['node'] ?? null;
        if (empty($node['status'])) {
            throw new BillingException('Shopify did not return this charge.', 502);
        }
        $trialEnd = (! empty($node['trialDays']) && ! empty($node['createdAt']))
            ? \Carbon\Carbon::parse($node['createdAt'])->addDays((int) $node['trialDays'])->toIso8601String()
            : null;
        $this->applyStatus($subscription, $node['status'], $node['currentPeriodEnd'] ?? $trialEnd, true);

        return $subscription->refresh();
    }

    /** The merchant's return from Shopify's approval page. */
    public function verifyAndRecord(string $businessId, string $subscriptionId): Subscription
    {
        if (! self::connectionClass()) {
            throw new BillingException('Shopify billing is not available.', 501);
        }
        $subscription = \Illuminate\Support\Str::isUuid($subscriptionId) ? Subscription::system()->find($subscriptionId) : null;
        if (! $subscription || $subscription->business_id !== $businessId || $subscription->provider !== 'shopify') {
            throw new BillingException('Subscription not found.', 404);
        }
        $this->sync($subscription);
        if ($subscription->status === 'active') {
            return $subscription;
        }
        if ($subscription->status === 'cancelled') {
            throw new BillingException('This charge was declined or has expired in Shopify. Choose your plan again to start a new one.');
        }
        throw new BillingException('This charge has not been approved in Shopify yet.');
    }

    private function cancelInShopify(Subscription $subscription): void
    {
        if (! $subscription->shopify_subscription_id || ! $subscription->shopify_shop_domain) {
            return;
        }
        $token = $this->accessToken($subscription->business_id, $subscription->shopify_shop_domain);
        $json = $this->graphql($subscription->shopify_shop_domain, $token, self::APP_SUBSCRIPTION_CANCEL, ['id' => $subscription->shopify_subscription_id]);
        $errors = collect($json['data']['appSubscriptionCancel']['userErrors'] ?? $json['errors'] ?? [])->pluck('message')->filter()->implode('; ');
        if ($errors !== '') {
            throw new BillingException("Shopify couldn't cancel the charge: {$errors}");
        }
    }

    public function cancel(Subscription $subscription, bool $atCycleEnd): Subscription
    {
        if ($atCycleEnd) {
            $subscription->update(['cancel_at_cycle_end' => true]);

            return $subscription;
        }
        $this->cancelInShopify($subscription);
        $subscription->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);

        return $subscription;
    }

    /** Scheduler: end a plan cancelled "at period end" just before it would renew. */
    public function applyScheduledCancel(Subscription $subscription): void
    {
        $this->sync($subscription);
        if ($subscription->status !== 'active' || ! $subscription->cancel_at_cycle_end) {
            return;
        }
        if ($subscription->current_end && $subscription->current_end->getTimestamp() - time() > self::CANCEL_LEAD_SECONDS) {
            return;
        }
        $this->cancelInShopify($subscription);
        $subscription->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);
        Log::info('[shopify-billing] plan ended at period end', ['subscription_id' => $subscription->id]);
    }

    /** Shopify sends no webhook on a plain renewal: refresh a period that has run out. */
    public function refreshPeriod(Subscription $subscription): void
    {
        if ($subscription->current_end && $subscription->current_end->isFuture()) {
            return;
        }
        try {
            $this->sync($subscription);
        } catch (BillingException $e) {
            if (in_array($e->status, [401, 404], true)) {
                $subscription->update(['status' => 'cancelled', 'cancel_at_cycle_end' => false]);

                return;
            }
            Log::warning('[shopify-billing] could not refresh the billing period', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::warning('[shopify-billing] could not refresh the billing period', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
        }
    }
}
