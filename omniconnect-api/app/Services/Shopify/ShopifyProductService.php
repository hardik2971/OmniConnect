<?php

namespace App\Services\Shopify;

use App\Jobs\Shopify\SyncShopifyProducts;
use App\Models\Business;
use App\Models\Product;
use App\Models\ShopifyConnection;
use App\Services\Commerce\CommerceConstants;
use App\Services\Commerce\ProductCatalogSyncService;
use Carbon\CarbonImmutable;

/** Copies the active products of a Shopify store into Products, where they stay read-only. */
class ShopifyProductService
{
    public const SOURCE = 'shopify';

    public const SCOPE = 'read_products';

    public const PER_PAGE = 50;

    private const STALLED_MINUTES = 10;

    private const QUERY = <<<'GQL'
        query Products($first: Int!, $after: String) {
          shop { currencyCode }
          products(first: $first, after: $after, sortKey: ID, query: "status:active") {
            pageInfo { hasNextPage endCursor }
            nodes {
              id title description onlineStoreUrl updatedAt tracksInventory totalInventory
              featuredMedia { preview { image { url } } }
              variants(first: 1) { nodes { sku price compareAtPrice availableForSale } }
            }
          }
        }
        GQL;

    public function __construct(private ShopifyService $shopify) {}

    public function status(string $businessId): array
    {
        $c = $this->shopify->connectionFor($businessId);

        return [
            'connected' => $c !== null,
            // Stores linked before this feature have to allow reading products once.
            'needs_permission' => $c !== null && ! $this->allowed($c),
            'syncing' => $c && $this->isRunning($c), 'error' => $c?->product_sync_status === 'failed' ? $c->product_sync_error : null,
            'last_synced_at' => $c?->products_synced_at?->toIso8601String(),
            'products_count' => Product::query()->where('source', self::SOURCE)->count(),
        ];
    }

    public function allowed(ShopifyConnection $c): bool
    {
        return (bool) array_intersect([self::SCOPE, 'write_products'], array_map('trim', explode(',', (string) $c->scope)));
    }

    public function isRunning(ShopifyConnection $c): bool
    {
        return $c->product_sync_status === 'running' && $c->product_sync_progress_at?->gt(now()->subMinutes(self::STALLED_MINUTES));
    }

    public function start(ShopifyConnection $c): void
    {
        if (! $this->allowed($c)) {
            throw new ShopifyException('Reconnect your store once and allow reading products.', 409);
        }
        $started = now()->startOfSecond();
        $claimed = ShopifyConnection::whereKey($c->id)->where(fn ($q) => $q->where('product_sync_status', '<>', 'running')
            ->orWhereNull('product_sync_progress_at')->orWhere('product_sync_progress_at', '<', now()->subMinutes(self::STALLED_MINUTES)))
            ->update(['product_sync_status' => 'running', 'product_sync_error' => null, 'product_sync_started_at' => $started, 'product_sync_progress_at' => $started]);
        if (! $claimed) {
            throw new ShopifyException('A sync is already running.', 409);
        }
        SyncShopifyProducts::dispatch($c->business_id, $c->id, $started->timestamp);
    }

    /** @return array{0: array, 1: ?string, 2: ?string} [products, next cursor, currency] */
    public function page(ShopifyConnection $c, ?string $after): array
    {
        $json = $this->shopify->graphql($c->shop_domain, $this->shopify->getAccessToken($c->business_id), self::QUERY, ['first' => self::PER_PAGE, 'after' => $after]);
        if (! isset($json['data']['products'])) {
            $denied = ($json['errors'][0]['extensions']['code'] ?? '') === 'ACCESS_DENIED';
            throw new ShopifyException($denied ? 'Reconnect your store once and allow reading products.' : 'Shopify did not give the list of products. Try again later.', 422);
        }
        $p = $json['data']['products'];

        return [$p['nodes'] ?? [], ! empty($p['pageInfo']['hasNextPage']) ? $p['pageInfo']['endCursor'] : null, $json['data']['shop']['currencyCode'] ?? null];
    }

    public function save(ShopifyConnection $c, array $p, ?string $currency, \DateTimeInterface $seenAt): void
    {
        $product = Product::query()->firstOrNew(['external_id' => $this->prefix($c).basename((string) $p['id'])]);
        $variant = $p['variants']['nodes'][0] ?? [];
        $money = fn ($v) => is_numeric($v) && $v >= 0 ? min((float) $v, CommerceConstants::PRODUCT_PRICE_MAX) : null;
        $price = $money($variant['price'] ?? null);
        $regular = $money($variant['compareAtPrice'] ?? null);
        $onSale = $price !== null && $regular !== null && $regular > $price;
        $link = fn ($v) => is_string($v) && strlen($v) <= 2048 && str_starts_with($v, 'https://') ? $v : null;
        $values = [
            'source' => self::SOURCE, 'name' => mb_substr((string) $p['title'], 0, 255), 'sku' => mb_substr((string) ($variant['sku'] ?? ''), 0, 100) ?: null,
            'price' => $onSale ? $regular : $price, 'sale_price' => $onSale ? $price : null, 'currency' => $currency ?: $c->currency,
            'stock' => ! empty($p['tracksInventory']) ? max(0, (int) ($p['totalInventory'] ?? 0)) : null,
            // A tracked product with no stock may still be sold on back order.
            'availability' => empty($p['tracksInventory']) || ($p['totalInventory'] ?? 0) > 0 || ! empty($variant['availableForSale']) ? 'in_stock' : 'out_of_stock',
            'description' => mb_substr(trim((string) ($p['description'] ?? '')), 0, CommerceConstants::PRODUCT_DESCRIPTION_MAX_LENGTH) ?: null,
            'image_url' => $link($p['featuredMedia']['preview']['image']['url'] ?? null), 'product_url' => $link($p['onlineStoreUrl'] ?? null),
        ];
        $product->forceFill($values);
        if ($product->exists && $product->meta_synced_at && $product->isDirty(array_keys($values))) {
            $product->meta_synced_at = null; // out of date in the WhatsApp catalog until the next sync there
        }
        $product->forceFill(['external_updated_at' => isset($p['updatedAt']) ? CarbonImmutable::parse($p['updatedAt']) : null, 'store_seen_at' => $seenAt])->save();
    }

    /** Products the full run did not meet were removed, or are no longer active, in the store. */
    public function removeUnseen(ShopifyConnection $c, \DateTimeInterface $since): void
    {
        $business = Business::findOrFail($c->business_id);
        Product::query()->where('source', self::SOURCE)->where('external_id', 'like', addcslashes($this->prefix($c), '%_\\').'%')
            ->where(fn ($q) => $q->whereNull('store_seen_at')->orWhere('store_seen_at', '<', $since))
            ->get()->each(function (Product $p) use ($business) {
                app(ProductCatalogSyncService::class)->remove($business, $p);
                $p->delete();
            });
    }

    private function prefix(ShopifyConnection $c): string
    {
        return $c->shop_domain.'#';
    }
}
