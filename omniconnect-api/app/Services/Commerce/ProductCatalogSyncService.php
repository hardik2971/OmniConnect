<?php

namespace App\Services\Commerce;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\Product;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Pushes local products into the business's connected Meta (WhatsApp) commerce catalog with the
 * Graph API batch endpoint (POST /{catalog_id}/items_batch, item_type PRODUCT_ITEM, upsert), so the
 * catalog and product messages show what the merchant manages here. Runs in the current Tenant context.
 */
class ProductCatalogSyncService
{
    /** Meta accepts up to 5,000 requests per items_batch call; keep calls small and fast. */
    public const BATCH_SIZE = 100;

    public function __construct(private WhatsAppCloudService $cloud, private CheckoutSettingsService $settings) {}

    /**
     * Sync the given products (all when $ids is null). Each product ends with meta_synced_at set or
     * meta_sync_error explaining why Meta (or a missing field) rejected it.
     *
     * @return array{synced: int, failed: int, errors: array<string, string>}
     */
    public function sync(Business $business, ?array $ids = null): array
    {
        if (! $business->catalog_id) {
            throw new CatalogSyncException('Connect your WhatsApp catalog first (Commerce → Catalog → WhatsApp catalog).');
        }
        if (! $business->access_token) {
            throw new CatalogSyncException('Connect your WhatsApp Business account first.');
        }
        $products = Product::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('created_at')->get();
        $errors = [];
        $synced = 0;
        $ready = [];
        foreach ($products as $product) {
            if ($problem = $this->missingField($product)) {
                $errors[$product->id] = $problem;
                $product->forceFill(['meta_sync_error' => $problem])->save();

                continue;
            }
            $ready[] = $product;
        }

        foreach (array_chunk($ready, self::BATCH_SIZE) as $chunk) {
            $chunk = collect($chunk);
            try {
                $res = $this->cloud->graph($business, 'POST', $business->catalog_id.'/items_batch', [
                    'item_type' => 'PRODUCT_ITEM',
                    'allow_upsert' => true,
                    'requests' => $chunk->map(fn (Product $p) => ['method' => 'UPDATE', 'data' => $this->itemData($business, $p)])->values()->all(),
                ]);
            } catch (WhatsAppException|\Throwable $e) {
                Log::warning('[catalog sync] items_batch failed', ['business' => $business->id, 'error' => $e->getMessage()]);
                foreach ($chunk as $p) {
                    $errors[$p->id] = $e->getMessage();
                    $p->forceFill(['meta_sync_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                }

                continue;
            }
            $rejected = $this->rejections((array) ($res['response'] ?? $res), $chunk);
            foreach ($chunk as $p) {
                if (isset($rejected[$p->id])) {
                    $errors[$p->id] = $rejected[$p->id];
                    $p->forceFill(['meta_sync_error' => mb_substr($rejected[$p->id], 0, 1000)])->save();

                    continue;
                }
                $p->forceFill([
                    'retailer_id' => $p->catalogRetailerId(),
                    'meta_synced_at' => now(),
                    'meta_sync_error' => null,
                ])->save();
                $synced++;
            }
        }

        return ['synced' => $synced, 'failed' => count($errors), 'errors' => $errors];
    }

    /** Remove a product from the Meta catalog (best effort; used when it is deleted here). */
    public function remove(Business $business, Product $product): void
    {
        // Only products that were pushed (or linked to a catalog item by retailer id) live in the catalog.
        if (! $business->catalog_id || ! $business->access_token || (! $product->meta_synced_at && ! $product->retailer_id)) {
            return;
        }
        try {
            $this->cloud->graph($business, 'POST', $business->catalog_id.'/items_batch', [
                'item_type' => 'PRODUCT_ITEM',
                'requests' => [['method' => 'DELETE', 'data' => ['id' => $product->catalogRetailerId()]]],
            ]);
        } catch (\Throwable $e) {
            Log::info('[catalog sync] delete failed', ['product' => $product->id, 'error' => $e->getMessage()]);
        }
    }

    private function missingField(Product $p): ?string
    {
        if ($p->price === null || (float) $p->price <= 0) {
            return 'Add a price before syncing to WhatsApp.';
        }
        if (! $p->image_url) {
            return 'Add an image URL before syncing — WhatsApp catalogs need a product image.';
        }

        return null;
    }

    /** One PRODUCT_ITEM in Meta's catalog feed format. */
    public function itemData(Business $business, Product $p): array
    {
        $currency = strtoupper($p->currency ?: $this->settings->storeCurrency());
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '').' '.$currency;
        $outOfStock = $p->availability === 'out_of_stock' || ($p->stock !== null && $p->stock <= 0);
        $digits = preg_replace('/\D+/', '', (string) $business->phone_number);
        $websites = is_array($business->websites) ? array_values(array_filter($business->websites)) : [];
        $link = $digits ? 'https://wa.me/'.$digits : ($websites[0] ?? rtrim((string) config('app.url'), '/'));

        $data = [
            'id' => $p->catalogRetailerId(),
            'title' => $p->name,
            'description' => $p->description ?: $p->name,
            'availability' => $outOfStock ? 'out of stock' : 'in stock',
            'condition' => 'new',
            'price' => $money($p->price),
            'link' => $p->product_url ?: (is_string($link) ? $link : rtrim((string) config('app.url'), '/')),
            'image_link' => $p->image_url,
            'brand' => $business->display_name ?: $business->name,
            'status' => $p->is_active === false ? 'archived' : 'active',
        ];
        if ($p->sale_price !== null && (float) $p->sale_price > 0 && (float) $p->sale_price < (float) $p->price) {
            $data['sale_price'] = $money($p->sale_price);
        }
        if ($p->stock !== null) {
            $data['quantity_to_sell_on_facebook'] = (int) $p->stock;
        }

        return $data;
    }

    /** product id => error, from items_batch validation_status (errors only; warnings are ignored). */
    private function rejections(array $res, Collection $chunk): array
    {
        $byRetailer = $chunk->keyBy(fn (Product $p) => $p->catalogRetailerId());
        $out = [];
        foreach ((array) ($res['validation_status'] ?? []) as $status) {
            $errs = array_filter((array) ($status['errors'] ?? []));
            $product = $byRetailer->get((string) ($status['retailer_id'] ?? ''));
            if ($errs && $product) {
                $out[$product->id] = implode(' ', array_map(fn ($e) => (string) ($e['message'] ?? 'Rejected by Meta.'), $errs));
            }
        }

        return $out;
    }
}
