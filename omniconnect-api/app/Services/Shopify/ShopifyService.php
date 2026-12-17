<?php

namespace App\Services\Shopify;

use App\Jobs\Shopify\RegisterShopifyWebhooksJob;
use App\Models\DiscountCode;
use App\Models\ShopifyAddonSubscription;
use App\Models\ShopifyConnection;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shopify OAuth, connection lifecycle and the Admin GraphQL client (port of shopify.service.ts).
 *
 * The install begins on Shopify's side, so the OAuth callback stores the store UNCLAIMED
 * (business_id NULL) and hands the browser a short-lived claim token; POST /claim binds it to
 * the signed-in business.
 */
class ShopifyService
{
    private const SHOP_INFO_QUERY = '{ shop { id name email currencyCode myshopifyDomain } }';

    private const WEBHOOK_CREATE_MUTATION = <<<'GQL'
      mutation webhookSubscriptionCreate($topic: WebhookSubscriptionTopic!, $sub: WebhookSubscriptionInput!) {
        webhookSubscriptionCreate(topic: $topic, webhookSubscription: $sub) {
          webhookSubscription { id }
          userErrors { field message }
        }
      }
    GQL;

    private const WEBHOOK_LIST_QUERY = <<<'GQL'
      query {
        webhookSubscriptions(first: 250) {
          edges { node { id endpoint { __typename ... on WebhookHttpEndpoint { callbackUrl } } } }
        }
      }
    GQL;

    private const WEBHOOK_DELETE_MUTATION = <<<'GQL'
      mutation webhookSubscriptionDelete($id: ID!) { webhookSubscriptionDelete(id: $id) { userErrors { message } } }
    GQL;

    private const TAGS_ADD_MUTATION = <<<'GQL'
      mutation tagsAdd($id: ID!, $tags: [String!]!) { tagsAdd(id: $id, tags: $tags) { userErrors { field message } } }
    GQL;

    private const FULFILLMENT_ORDER_ORDER_QUERY = <<<'GQL'
      query fulfillmentOrderOrderId($id: ID!) { fulfillmentOrder(id: $id) { order { legacyResourceId } } }
    GQL;

    // ─── Signed tokens (OAuth state + claim token) ───────────────────────────

    public function signToken(array $claims, int $ttlSeconds): string
    {
        return Crypt::encryptString(json_encode($claims + ['exp' => time() + $ttlSeconds]));
    }

    /** Decoded claims, or null when the token is forged, malformed or expired. */
    public function readToken(string $token): ?array
    {
        try {
            $claims = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return null;
        }
        if (! is_array($claims) || (int) ($claims['exp'] ?? 0) < time()) {
            return null;
        }

        return $claims;
    }

    // ─── OAuth ───────────────────────────────────────────────────────────────

    /** Consent URL for a shop. The state carries only the (signed) shop — no account id. */
    public function buildConsentUrl(string $shop): string
    {
        if (! ShopifyConfig::isConfigured()) {
            throw ShopifyException::notConfigured();
        }
        $state = $this->signToken(['shop' => $shop, 'purpose' => ShopifyConfig::STATE_PURPOSE], ShopifyConfig::STATE_TTL_SECONDS);

        return ShopifyConfig::authorizeUrl($shop).'?'.http_build_query([
            'client_id' => ShopifyConfig::apiKey(),
            'scope' => ShopifyConfig::scopes(),
            'redirect_uri' => ShopifyConfig::redirectUri(),
            'state' => $state,
        ]);
    }

    /**
     * Shopify signs OAuth redirects: HMAC-SHA256 (hex) over the query params except
     * hmac/signature, sorted by key, joined as k=v&… with the app secret.
     */
    public function verifyOAuthHmac(array $query): bool
    {
        $hmac = $query['hmac'] ?? null;
        $secret = ShopifyConfig::apiSecret();
        if (! is_string($hmac) || $hmac === '' || ! $secret) {
            return false;
        }
        unset($query['hmac'], $query['signature']);
        ksort($query);
        $message = collect($query)
            ->filter(fn ($v) => $v !== null)
            ->map(fn ($v, $k) => $k.'='.(is_array($v) ? json_encode($v) : $v))
            ->implode('&');

        return hash_equals(hash_hmac('sha256', $message, $secret), $hmac);
    }

    /** GET /install — verify the admin's signed query and send the merchant straight to consent. */
    public function resolveInstallRedirect(array $query): string
    {
        if (! ShopifyConfig::isConfigured()) {
            throw ShopifyException::notConfigured();
        }
        if (! $this->verifyOAuthHmac($query)) {
            throw new ShopifyException('Shopify HMAC verification failed.', 401);
        }

        return $this->buildConsentUrl(ShopifyConfig::normalizeShopDomain($query['shop'] ?? ''));
    }

    /** Consent URL for the store already connected to this business (to grant new scopes). */
    public function buildReconnectUrl(string $businessId): string
    {
        $conn = $this->connectionFor($businessId);
        if (! $conn) {
            throw new ShopifyException('Shopify store is not connected.', 404);
        }

        return $this->buildConsentUrl(ShopifyConfig::normalizeShopDomain($conn->shop_domain));
    }

    /**
     * Finish OAuth: verify state + HMAC, exchange the code for a token, store the store as
     * UNCLAIMED and register webhooks. Returns [shop, claimToken].
     */
    public function handleCallback(array $query): array
    {
        $code = $query['code'] ?? null;
        $state = $query['state'] ?? null;
        $shopParam = $query['shop'] ?? null;
        if (! $code || ! $state || ! $shopParam) {
            throw new ShopifyException('Missing OAuth parameters.');
        }
        if (! ShopifyConfig::isConfigured()) {
            throw ShopifyException::notConfigured();
        }

        $claims = $this->readToken((string) $state);
        if (! $claims) {
            throw new ShopifyException('Invalid or expired authorization state.');
        }
        if (($claims['purpose'] ?? null) !== ShopifyConfig::STATE_PURPOSE || empty($claims['shop'])) {
            throw new ShopifyException('Invalid authorization state.');
        }
        if (! $this->verifyOAuthHmac($query)) {
            throw new ShopifyException('Shopify HMAC verification failed.', 401);
        }
        $shop = ShopifyConfig::normalizeShopDomain($shopParam);
        if ($shop !== $claims['shop']) {
            throw new ShopifyException('Shop mismatch.');
        }

        $tokens = $this->requestToken($shop, ['code' => $code, 'expiring' => '1']);
        $info = $this->fetchShopInfo($shop, $tokens['access_token']);
        $shopDomain = $info['myshopifyDomain'] ?? $shop;

        $tokenValues = $this->tokenColumns($tokens) + ['scope' => $tokens['scope'] ?? ShopifyConfig::scopes()];
        $values = [
            'shop_domain' => $shopDomain,
            'shop_id' => $info['id'] ?? null,
            'shop_name' => $info['name'] ?? null,
            'shop_email' => $info['email'] ?? null,
            'currency' => $info['currencyCode'] ?? null,
        ] + $tokenValues;

        $pending = ShopifyConnection::withoutGlobalScope('business')
            ->where('shop_domain', $shopDomain)->whereNull('business_id')->first();
        if ($pending) {
            $pending->fill($values)->save();
            $connection = $pending;
        } else {
            // Without model events: the tenant stamp must never claim a pending row (this
            // public request has no business; a long-lived worker could carry a stale one).
            $connection = ShopifyConnection::withoutEvents(
                fn () => ShopifyConnection::withoutGlobalScope('business')->create($values + ['automations_exempt' => false])
            );
        }

        // A claimed row for this shop takes the new token pair too (opening the app from the
        // Shopify admin renews a lapsed authorization without another claim).
        ShopifyConnection::withoutGlobalScope('business')
            ->where('shop_domain', $shopDomain)->whereNotNull('business_id')->get()
            ->each(fn (ShopifyConnection $c) => $c->fill($tokenValues)->save());

        RegisterShopifyWebhooksJob::dispatch($connection->id);

        $claimToken = $this->signToken(['shop' => $shopDomain, 'purpose' => ShopifyConfig::CLAIM_PURPOSE], ShopifyConfig::CLAIM_TTL_SECONDS);

        return [$shopDomain, $claimToken];
    }

    /** Bind the store the caller just authorized (proved by the claim token) to $businessId. */
    public function claimPendingConnection(string $businessId, string $claimToken): string
    {
        $claims = $this->readToken($claimToken);
        if (! $claims) {
            throw new ShopifyException('This Shopify connection link has expired. Please connect the store again.');
        }
        if (($claims['purpose'] ?? null) !== ShopifyConfig::CLAIM_PURPOSE || empty($claims['shop'])) {
            throw new ShopifyException('Invalid Shopify connection link.');
        }
        $shop = ShopifyConfig::normalizeShopDomain($claims['shop']);
        $this->assertNoPlanBilledElsewhere($businessId, $shop);
        $this->assertNoAddonBilledElsewhere($businessId, $shop);

        $base = fn () => ShopifyConnection::withoutGlobalScope('business');
        $pending = $base()->where('shop_domain', $shop)->whereNull('business_id')->first();
        if (! $pending) {
            if ($base()->where('shop_domain', $shop)->where('business_id', $businessId)->exists()) {
                return $shop; // double submit
            }
            throw new ShopifyException('This Shopify store is no longer awaiting connection. Please connect it again.');
        }

        $previousShop = $base()->where('business_id', $businessId)->value('shop_domain');
        $exempt = $pending->automations_exempt || $base()
            ->where('shop_domain', $shop)->where('id', '!=', $pending->id)
            ->where('business_id', $businessId)->where('automations_exempt', true)->exists();

        // Drop this business's previous store and any other claim on this shop, then take
        // ownership — in one transaction so a webhook never finds the shop ownerless.
        DB::transaction(function () use ($base, $pending, $businessId, $shop, $exempt) {
            $base()->where('id', '!=', $pending->id)
                ->where(fn ($q) => $q->where('business_id', $businessId)->orWhere('shop_domain', $shop))
                ->delete();
            $pending->business_id = $businessId;
            $pending->automations_exempt = $exempt;
            $pending->save();
        });
        if ($previousShop && $previousShop !== $shop) {
            $this->forgetStoreDiscounts($businessId);
        }
        Log::info('[Shopify] store claimed', ['shop' => $shop, 'business_id' => $businessId]);

        return $shop;
    }

    private function assertNoPlanBilledElsewhere(string $businessId, ?string $keepShop = null): void
    {
        if ($shop = ShopifyPlanLookup::liveShopifyPlanShop($businessId, $keepShop)) {
            throw new ShopifyException("Your plan is billed through {$shop}. Cancel the plan in Billing first, or uninstall the app from that store in Shopify.");
        }
    }

    private function assertNoAddonBilledElsewhere(string $businessId, ?string $keepShop = null): void
    {
        $current = ShopifyConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $current || $current->shop_domain === $keepShop) {
            return;
        }
        $billed = ShopifyAddonSubscription::withoutGlobalScope('business')
            ->where('shop_domain', $current->shop_domain)
            ->whereIn('status', ShopifyConfig::ADDON_BILLED_STATUSES)->exists();
        if ($billed) {
            throw new ShopifyException("Shopify automations are billed through {$current->shop_domain}. Cancel them in Billing first, or uninstall the app from that store in Shopify.");
        }
    }

    // ─── Status / disconnect ─────────────────────────────────────────────────

    public function connectionFor(string $businessId): ?ShopifyConnection
    {
        return ShopifyConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
    }

    public function getConnectionStatus(string $businessId): array
    {
        $conn = $this->connectionFor($businessId);
        if (! $conn) {
            return ['connected' => false];
        }

        return [
            'connected' => true,
            'shop_domain' => $conn->shop_domain,
            'shop_name' => $conn->shop_name,
            'shop_email' => $conn->shop_email,
            'currency' => $conn->currency,
            'scope' => $conn->scope,
            'connected_at' => $conn->created_at?->toIso8601String(),
            // false = the store was connected before we asked for it: reconnect once to allow it.
            'permissions' => collect(array_keys(ShopifyConfig::FEATURE_SCOPES))
                ->mapWithKeys(fn ($f) => [$f => ShopifyConfig::allows($conn->scope, $f)])->all(),
        ];
    }

    public function disconnect(string $businessId): void
    {
        $conn = $this->connectionFor($businessId);
        if (! $conn) {
            return;
        }
        $this->assertNoPlanBilledElsewhere($businessId);
        $this->assertNoAddonBilledElsewhere($businessId);
        // Shopify has no token-revoke endpoint; dropping the row makes later webhooks resolve to nobody.
        $conn->delete();
        $this->forgetStoreDiscounts($businessId);
    }

    /** Discount ids belong to the store that left: codes show as "not in the store" until pushed again. */
    private function forgetStoreDiscounts(string $businessId): void
    {
        DiscountCode::withoutGlobalScope('business')->where('business_id', $businessId)
            ->update(['shopify_discount_id' => null, 'shopify_error' => null]);
    }

    /** Owner business of a shop (claimed rows only), or null. */
    public function businessIdForShop(string $shopDomain): ?string
    {
        return ShopifyConnection::claimedForShop($shopDomain)?->business_id;
    }

    // ─── Tokens ──────────────────────────────────────────────────────────────

    /** A valid Admin API token for the business's connected store. */
    public function getAccessToken(string $businessId): string
    {
        $token = $this->readConnectionToken($this->connectionFor($businessId));
        if (! $token) {
            throw new ShopifyException('Shopify store is not connected.');
        }

        return $token;
    }

    /** A valid token for one particular store of this business (billing must reach that store). */
    public function getShopAccessToken(string $businessId, string $shopDomain): string
    {
        $conn = ShopifyConnection::withoutGlobalScope('business')
            ->where('business_id', $businessId)->where('shop_domain', $shopDomain)->first();
        $token = $this->readConnectionToken($conn);
        if (! $token) {
            throw new ShopifyException("{$shopDomain} is no longer connected, so its Shopify billing can't be reached from here. Reconnect the store, or manage the charge in Shopify admin → Settings → Billing.");
        }

        return $token;
    }

    public function readConnectionToken(?ShopifyConnection $conn): ?string
    {
        if (! $conn || ! $conn->access_token_encrypted) {
            return null;
        }
        $expiresAt = $conn->access_token_expires_at;
        if ($expiresAt && $expiresAt->getTimestamp() - time() < ShopifyConfig::TOKEN_REFRESH_MARGIN_SECONDS) {
            return $this->refreshConnectionToken($conn);
        }

        return $conn->access_token_encrypted;
    }

    /** Swap the refresh token for a new pair (Shopify rotates both) and save it quietly. */
    public function refreshConnectionToken(ShopifyConnection $conn): string
    {
        $lapsed = fn () => new ShopifyException("{$conn->shop_domain}'s Shopify authorization has lapsed. Open the app from the Shopify admin to renew it.");

        return Cache::lock('shopify-refresh:'.$conn->id, 30)->block(20, function () use ($conn, $lapsed) {
            $conn->refresh();
            // Another worker may have refreshed while we waited for the lock.
            if ($conn->access_token_expires_at && $conn->access_token_expires_at->getTimestamp() - time() >= ShopifyConfig::TOKEN_REFRESH_MARGIN_SECONDS) {
                return $conn->access_token_encrypted;
            }
            $refresh = $conn->refresh_token_encrypted;
            if (! $refresh) {
                throw $lapsed();
            }
            try {
                $tokens = $this->requestToken($conn->shop_domain, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
            } catch (ShopifyException $e) {
                $expiredByDate = $conn->refresh_token_expires_at && $conn->refresh_token_expires_at->isPast();
                if ($e->upstreamStatus === 401 && ! $expiredByDate) {
                    throw $e;
                }
                Log::warning('[Shopify] access token refresh failed', ['shop' => $conn->shop_domain, 'error' => $e->getMessage()]);
                throw $lapsed();
            }
            $conn->timestamps = false;
            $conn->fill($this->tokenColumns($tokens) + (! empty($tokens['scope']) ? ['scope' => $tokens['scope']] : []))->save();
            $conn->timestamps = true;

            return $tokens['access_token'];
        });
    }

    /** Renew claimed stores whose refresh token is close to expiring. Returns how many renewed. */
    public function renewExpiringRefreshTokens(): int
    {
        $renewed = 0;
        ShopifyConnection::withoutGlobalScope('business')
            ->whereNotNull('business_id')->whereNotNull('refresh_token_encrypted')
            ->where('refresh_token_expires_at', '>', now())
            ->where('refresh_token_expires_at', '<', now()->addDays(ShopifyConfig::REFRESH_TOKEN_RENEW_WITHIN_DAYS))
            ->get()
            ->each(function (ShopifyConnection $conn) use (&$renewed) {
                try {
                    $this->refreshConnectionToken($conn);
                    $renewed++;
                } catch (\Throwable $e) {
                    Log::warning('[Shopify] could not renew a refresh token', ['shop' => $conn->shop_domain, 'error' => $e->getMessage()]);
                }
            });

        return $renewed;
    }

    private function requestToken(string $shop, array $body): array
    {
        try {
            $res = Http::asForm()->acceptJson()->timeout(15)->post(ShopifyConfig::tokenUrl($shop), [
                'client_id' => ShopifyConfig::apiKey(),
                'client_secret' => ShopifyConfig::apiSecret(),
            ] + $body);
        } catch (\Throwable $e) {
            throw new ShopifyException('Could not reach Shopify. Please try again.', 502);
        }
        $json = $res->json() ?? [];
        if (! $res->successful() || empty($json['access_token'])) {
            $reason = $json['error_description'] ?? $json['error'] ?? 'unknown error';
            throw new ShopifyException("Shopify token request failed ({$res->status()}): {$reason}", 400, $res->status());
        }

        return $json;
    }

    private function tokenColumns(array $tokens): array
    {
        $at = fn ($seconds) => $seconds ? now()->addSeconds((int) $seconds) : null;

        return [
            'access_token_encrypted' => $tokens['access_token'],
            'access_token_expires_at' => $at($tokens['expires_in'] ?? null),
            'refresh_token_encrypted' => $tokens['refresh_token'] ?? null,
            'refresh_token_expires_at' => $at($tokens['refresh_token_expires_in'] ?? null),
        ];
    }

    // ─── Admin GraphQL ───────────────────────────────────────────────────────

    /** Minimal Admin GraphQL caller. Non-2xx throws ShopifyException with upstreamStatus. */
    public function graphql(string $shop, string $accessToken, string $query, array $variables = []): array
    {
        try {
            $res = Http::withHeaders(['X-Shopify-Access-Token' => $accessToken])
                ->acceptJson()->timeout(20)
                ->post(ShopifyConfig::graphqlUrl($shop), ['query' => $query, 'variables' => (object) $variables]);
        } catch (\Throwable $e) {
            throw new ShopifyException('Could not reach Shopify. Please try again.', 502);
        }
        if (! $res->successful()) {
            throw new ShopifyException("Shopify GraphQL request failed ({$res->status()})", 400, $res->status());
        }

        return $res->json() ?? [];
    }

    private function fetchShopInfo(string $shop, string $token): array
    {
        try {
            return $this->graphql($shop, $token, self::SHOP_INFO_QUERY)['data']['shop'] ?? [];
        } catch (\Throwable $e) {
            Log::warning('[Shopify] could not fetch shop info', ['shop' => $shop, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /** Register the webhook topics against our receiver and prune subscriptions pointing elsewhere. */
    public function registerWebhooks(ShopifyConnection $conn): void
    {
        $token = $this->readConnectionToken($conn);
        if (! $token) {
            return;
        }
        $shop = $conn->shop_domain;
        $callbackUrl = ShopifyConfig::webhookUrl();
        foreach (ShopifyConfig::WEBHOOK_TOPICS as $topic) {
            try {
                $json = $this->graphql($shop, $token, self::WEBHOOK_CREATE_MUTATION, [
                    'topic' => $topic, 'sub' => ['callbackUrl' => $callbackUrl, 'format' => 'JSON'],
                ]);
                // A refused topic (e.g. no access to protected customer data) answers 200 with top-level errors.
                $errors = collect($json['errors'] ?? [])->merge($json['data']['webhookSubscriptionCreate']['userErrors'] ?? [])
                    ->reject(fn ($e) => preg_match('/already/i', $e['message'] ?? ''));
                if ($errors->isNotEmpty()) {
                    Log::warning("[Shopify] webhook {$topic} not registered", $errors->all());
                }
            } catch (\Throwable $e) {
                Log::warning("[Shopify] webhook {$topic} registration failed", ['error' => $e->getMessage()]);
            }
        }

        try {
            $edges = $this->graphql($shop, $token, self::WEBHOOK_LIST_QUERY)['data']['webhookSubscriptions']['edges'] ?? [];
            foreach ($edges as $edge) {
                $url = $edge['node']['endpoint']['callbackUrl'] ?? null;
                if (! $url || $url === $callbackUrl) {
                    continue;
                }
                try {
                    $this->graphql($shop, $token, self::WEBHOOK_DELETE_MUTATION, ['id' => $edge['node']['id']]);
                } catch (\Throwable $e) {
                    Log::warning('[Shopify] could not prune webhook subscription', ['url' => $url]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[Shopify] webhook prune failed', ['error' => $e->getMessage()]);
        }
    }

    /** Tag an order ("COD Confirmed" / "COD Cancelled"). Best-effort. */
    public function addOrderTags(string $businessId, string $shopDomain, string $shopifyOrderId, array $tags): bool
    {
        try {
            $token = $this->getAccessToken($businessId);
            $json = $this->graphql($shopDomain, $token, self::TAGS_ADD_MUTATION, [
                'id' => "gid://shopify/Order/{$shopifyOrderId}", 'tags' => $tags,
            ]);
            $errors = $json['data']['tagsAdd']['userErrors'] ?? [];
            if ($errors) {
                Log::warning('[Shopify] tagsAdd userErrors', $errors);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[Shopify] tagsAdd failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** The order's numeric id behind a FulfillmentOrder gid, or null. */
    public function getOrderIdFromFulfillmentOrder(string $businessId, string $shopDomain, string $fulfillmentOrderId): ?string
    {
        try {
            $token = $this->getAccessToken($businessId);
            $json = $this->graphql($shopDomain, $token, self::FULFILLMENT_ORDER_ORDER_QUERY, ['id' => $fulfillmentOrderId]);

            return $json['data']['fulfillmentOrder']['order']['legacyResourceId'] ?? null;
        } catch (\Throwable $e) {
            Log::warning('[Shopify] fulfillmentOrder→order lookup failed', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
