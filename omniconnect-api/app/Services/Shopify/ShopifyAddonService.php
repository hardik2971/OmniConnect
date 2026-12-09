<?php

namespace App\Services\Shopify;

use App\Models\ShopifyAddonSubscription;
use App\Models\ShopifyConnection;
use Illuminate\Support\Facades\Log;

/**
 * The "Shopify automations" add-on: $4.99 / 30 days on the store's own Shopify bill (a
 * recurring application charge via the Admin GraphQL appSubscription API). Port of
 * shopify-addon.service.ts + the billing helpers it uses. Cross-tenant lookups are explicit.
 */
class ShopifyAddonService
{
    public function __construct(private ShopifyService $shopify) {}

    private function connection(string $businessId): ?ShopifyConnection
    {
        return $this->shopify->connectionFor($businessId);
    }

    private function addons()
    {
        return ShopifyAddonSubscription::withoutGlobalScope('business');
    }

    /** Why the automations send ('plan' | 'addon'), or null when they don't. */
    public function automationsSource(string $businessId): ?string
    {
        $connection = $this->connection($businessId);
        if (! $connection) {
            return null;
        }
        if (ShopifyPlanLookup::hasActiveShopifyPlan($businessId)) {
            return 'plan';
        }
        $active = $this->addons()->where('shop_domain', $connection->shop_domain)->where('status', 'active')->exists();

        return $active ? 'addon' : null;
    }

    /** The gate every outbound Shopify automation passes before it claims its send. */
    public function hasAutomationsAccess(string $businessId): bool
    {
        return $this->automationsSource($businessId) !== null;
    }

    /** Mirror a Shopify status; a non-authoritative (webhook body) status never reopens a closed charge. */
    private function applyStatus(ShopifyAddonSubscription $addon, string $shopifyStatus, ?string $periodEnd, bool $authoritative): void
    {
        $next = ShopifyConfig::ADDON_STATUS_FROM_SHOPIFY[strtoupper($shopifyStatus)] ?? null;
        if (! $next) {
            return;
        }
        $terminal = fn ($s) => in_array($s, ShopifyConfig::ADDON_TERMINAL_STATUSES, true);
        if (! $authoritative && $terminal($addon->status) && ! $terminal($next)) {
            return;
        }
        $addon->status = $next;
        if ($periodEnd) {
            $addon->current_period_end = \Illuminate\Support\Carbon::parse($periodEnd);
        }
        if ($next === 'active' && ! $addon->activated_at) {
            $addon->activated_at = now();
        }
        if ($terminal($next) && ! $addon->ended_at) {
            $addon->ended_at = now();
        }
        $addon->save();
    }

    /** Re-read the charge from Shopify through whichever business owns the store now. */
    private function sync(ShopifyAddonSubscription $addon): void
    {
        if (! $addon->shopify_charge_id) {
            return;
        }
        $ownerId = $this->shopify->businessIdForShop($addon->shop_domain);
        if (! $ownerId) {
            throw new ShopifyException("{$addon->shop_domain} is no longer connected.");
        }
        $token = $this->shopify->getShopAccessToken($ownerId, $addon->shop_domain);
        $json = $this->shopify->graphql($addon->shop_domain, $token, ShopifyConfig::APP_SUBSCRIPTION_QUERY, ['id' => $addon->shopify_charge_id]);
        $node = $json['data']['node'] ?? null;
        if (empty($node['status'])) {
            throw new ShopifyException('Shopify did not return this charge.');
        }
        $this->applyStatus($addon, $node['status'], $node['currentPeriodEnd'] ?? null, true);
    }

    private static function messagesOf(?array $errors): string
    {
        return collect($errors ?? [])->pluck('message')->filter()->implode('; ');
    }

    /** Development stores (and every non-live server) get test charges. */
    private function isTestCharge(string $shop, string $token): bool
    {
        if (! ShopifyConfig::isLiveEnvironment()) {
            return true;
        }
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $isDev = $this->shopify->graphql($shop, $token, ShopifyConfig::DEV_STORE_QUERY)['data']['shop']['plan']['partnerDevelopment'] ?? null;
                if (is_bool($isDev)) {
                    return $isDev;
                }
            } catch (\Throwable $e) {
                Log::warning('[shopify-addon] could not tell whether the store is a development store', ['shop' => $shop, 'attempt' => $attempt]);
            }
        }
        throw new ShopifyException("We couldn't reach Shopify to start the charge. Please try again in a moment.", 502);
    }

    /** GET /addon */
    public function getState(string $businessId): array
    {
        $connection = $this->connection($businessId);
        $addon = $connection
            ? $this->addons()->where('shop_domain', $connection->shop_domain)->latest('created_at')->first()
            : null;

        if ($addon?->status === 'pending') {
            try {
                $this->sync($addon);
            } catch (\Throwable $e) {
                Log::warning('[shopify-addon] could not refresh a pending charge', ['addon_id' => $addon->id, 'error' => $e->getMessage()]);
            }
        }
        $source = $this->automationsSource($businessId);

        return [
            'connected' => (bool) $connection,
            'shop_domain' => $connection?->shop_domain,
            'price' => ShopifyConfig::ADDON_PRICE,
            'currency' => ShopifyConfig::ADDON_CURRENCY,
            'automations_active' => $source !== null,
            'source' => $source,
            'addon' => $addon ? [
                'id' => $addon->id,
                'status' => $addon->status,
                'current_period_end' => $addon->current_period_end?->toIso8601String(),
                'is_test' => $addon->is_test,
                'confirmation_url' => $addon->status === 'pending' ? $addon->confirmation_url : null,
            ] : null,
        ];
    }

    /** POST /addon — create a PENDING row, then the Shopify charge to approve. */
    public function startCheckout(string $businessId): array
    {
        $connection = $this->connection($businessId);
        if (! $connection) {
            throw new ShopifyException('Connect your Shopify store before activating Shopify automations.');
        }
        $shop = $connection->shop_domain;
        $source = $this->automationsSource($businessId);
        if ($source === 'addon') {
            throw new ShopifyException('Shopify automations are already active for this store.');
        }
        if ($source === 'plan') {
            throw new ShopifyException('Your plan billed through Shopify already includes Shopify automations.');
        }
        if ($this->addons()->where('shop_domain', $shop)->where('status', 'frozen')->exists()) {
            throw new ShopifyException("Your Shopify automations charge is on hold until the store's Shopify bill is paid.");
        }

        $token = $this->shopify->getShopAccessToken($businessId, $shop);
        $test = $this->isTestCharge($shop, $token);

        $addon = new ShopifyAddonSubscription([
            'shop_domain' => $shop, 'status' => 'pending', 'price_amount' => ShopifyConfig::ADDON_PRICE,
            'currency' => ShopifyConfig::ADDON_CURRENCY, 'is_test' => $test,
        ]);
        $addon->business_id = $businessId;
        $addon->save();

        try {
            // Back to the Shopify store page, which verifies the charge (Commerce → Shopify store).
            $returnUrl = ShopifyConfig::frontendUrl().'/commerce/shopify?'.http_build_query(['shopify_addon_id' => $addon->id]);
            $json = $this->shopify->graphql($shop, $token, ShopifyConfig::APP_SUBSCRIPTION_CREATE, [
                'name' => ShopifyConfig::ADDON_NAME,
                'returnUrl' => $returnUrl,
                'test' => $test,
                'lineItems' => [[
                    'plan' => ['appRecurringPricingDetails' => [
                        'price' => ['amount' => ShopifyConfig::ADDON_PRICE, 'currencyCode' => ShopifyConfig::ADDON_CURRENCY],
                        'interval' => 'EVERY_30_DAYS',
                    ]],
                ]],
            ]);
            $result = $json['data']['appSubscriptionCreate'] ?? null;
            $errors = self::messagesOf($result['userErrors'] ?? null) ?: self::messagesOf($json['errors'] ?? null);
            if ($errors) {
                throw new ShopifyException("Shopify refused the charge: {$errors}");
            }
            $chargeId = $result['appSubscription']['id'] ?? null;
            $confirmationUrl = $result['confirmationUrl'] ?? null;
            if (! $chargeId || ! $confirmationUrl) {
                throw new ShopifyException('Shopify returned no charge to approve.');
            }
            $addon->update(['shopify_charge_id' => $chargeId, 'confirmation_url' => $confirmationUrl]);
        } catch (\Throwable $e) {
            $addon->delete();
            throw $e;
        }

        // Earlier unapproved attempts lapse in Shopify; close them now that this one exists.
        $this->addons()->where('shop_domain', $shop)->where('status', 'pending')->where('id', '!=', $addon->id)
            ->update(['status' => 'expired', 'ended_at' => now()]);

        return ['addon_id' => $addon->id, 'confirmation_url' => $confirmationUrl];
    }

    /** POST /addon/verify — Shopify's own record decides the outcome. */
    public function verify(string $businessId, string $addonId): ShopifyAddonSubscription
    {
        $addon = $this->addons()->find($addonId);
        if (! $addon || $addon->business_id !== $businessId) {
            throw new ShopifyException('Shopify automations charge not found.', 404);
        }
        $this->sync($addon);
        $addon->refresh();
        if ($addon->status === 'active') {
            return $addon;
        }
        if ($addon->status === 'frozen') {
            throw new ShopifyException("This charge is on hold in Shopify until the store's Shopify bill is paid.");
        }
        if (in_array($addon->status, ShopifyConfig::ADDON_TERMINAL_STATUSES, true)) {
            throw new ShopifyException('This charge was declined or has expired in Shopify. Activate Shopify automations again to start a new one.');
        }
        throw new ShopifyException('This charge has not been approved in Shopify yet.');
    }

    /** POST /addon/cancel — tell Shopify first (it prorates), then close the row. */
    public function cancel(string $businessId): ShopifyAddonSubscription
    {
        $connection = $this->connection($businessId);
        if (! $connection) {
            throw new ShopifyException('Your Shopify store is not connected.');
        }
        $shop = $connection->shop_domain;
        $addon = $this->addons()->where('shop_domain', $shop)->whereIn('status', ShopifyConfig::ADDON_BILLED_STATUSES)
            ->latest('created_at')->first();
        if (! $addon?->shopify_charge_id) {
            throw new ShopifyException('Shopify automations are not active for this store.');
        }
        $token = $this->shopify->getShopAccessToken($businessId, $shop);
        $json = $this->shopify->graphql($shop, $token, ShopifyConfig::APP_SUBSCRIPTION_CANCEL, ['id' => $addon->shopify_charge_id]);
        $errors = self::messagesOf($json['data']['appSubscriptionCancel']['userErrors'] ?? null) ?: self::messagesOf($json['errors'] ?? null);
        if ($errors) {
            throw new ShopifyException("Shopify couldn't cancel the charge: {$errors}");
        }
        $addon->update(['status' => 'cancelled', 'ended_at' => now()]);

        return $addon;
    }

    /** app_subscriptions/update for an add-on charge. False when the charge isn't an add-on's. */
    public function handleWebhook(array $payload): bool
    {
        $charge = $payload['app_subscription'] ?? [];
        $chargeId = $charge['admin_graphql_api_id'] ?? null;
        if (! $chargeId) {
            return false;
        }
        $addon = $this->addons()->where('shopify_charge_id', $chargeId)->first();
        if (! $addon) {
            return false;
        }
        try {
            $this->sync($addon);
        } catch (\Throwable $e) {
            Log::warning('[shopify-addon] could not re-read charge; applying the webhook body', ['addon_id' => $addon->id]);
            if (! empty($charge['status'])) {
                $this->applyStatus($addon, $charge['status'], null, false);
            }
        }

        return true;
    }

    /** Close a store's open add-on charges (uninstall cancels every app charge). */
    public function endAddonsForShop(string $shopDomain, ?\DateTimeInterface $before = null): int
    {
        $query = $this->addons()->where('shop_domain', $shopDomain)->whereNotIn('status', ShopifyConfig::ADDON_TERMINAL_STATUSES);
        if ($before) {
            $query->where('created_at', '<=', $before);
        }

        return $query->update(['status' => 'cancelled', 'ended_at' => now()]);
    }
}
