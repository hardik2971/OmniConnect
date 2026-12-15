<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\Business;
use App\Models\Product;
use App\Models\ShopifyConnection;
use App\Models\WoocommerceConnection;
use App\Services\Commerce\CatalogSyncException;
use App\Services\Commerce\CheckoutSettingsService;
use App\Services\Commerce\CommerceConstants;
use App\Services\Commerce\ProductCatalogSyncService;
use App\Services\Shopify\ShopifyProductService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Commerce → Products: merchant catalog CRUD + push to the connected Meta (WhatsApp) catalog. */
class ProductController extends CrudController
{
    /** At or below this many left counts as low stock. */
    private const LOW_STOCK = 5;

    protected string $model = Product::class;

    protected array $searchable = ['name', 'sku', 'retailer_id'];

    protected array $filterable = ['availability', 'is_active', 'source'];

    /** What the store decides about a product copied from it. The rest (visibility, catalog id) is ours. */
    private const STORE_FIELDS = ['name', 'sku', 'price', 'sale_price', 'stock', 'currency', 'description', 'image_url', 'product_url', 'availability'];

    protected array $sortable = ['created_at', 'updated_at', 'name', 'price', 'stock'];

    /** ?inventory=in_stock|low_stock|out_of_stock|untracked */
    protected function query(Request $request): Builder
    {
        $out = fn ($q) => $q->where('availability', 'out_of_stock')->orWhere('stock', '<=', 0);

        return match ($request->query('inventory')) {
            'out_of_stock' => parent::query($request)->where($out),
            'low_stock' => parent::query($request)->where('availability', '<>', 'out_of_stock')->whereBetween('stock', [1, self::LOW_STOCK]),
            'in_stock' => parent::query($request)->where('availability', '<>', 'out_of_stock')->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0)),
            'untracked' => parent::query($request)->whereNull('stock'),
            default => parent::query($request),
        };
    }

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'sku' => ['nullable', 'string', 'max:100'],
            'retailer_id' => ['nullable', 'string', 'max:100'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:'.CommerceConstants::PRODUCT_PRICE_MAX],
            'sale_price' => ['nullable', 'numeric', 'min:0', 'max:'.CommerceConstants::PRODUCT_PRICE_MAX],
            'stock' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'currency' => ['nullable', 'string', 'max:8'],
            'description' => ['nullable', 'string', 'max:'.CommerceConstants::PRODUCT_DESCRIPTION_MAX_LENGTH],
            'image_url' => ['nullable', 'string', 'max:2048'],
            'product_url' => ['nullable', 'url:http,https', 'max:2048'],
            'availability' => ['sometimes', 'string', Rule::in(CommerceConstants::PRODUCT_AVAILABILITY)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function isStoreManaged(Model $product): bool
    {
        return $product->exists && match ($product->source) {
            WoocommerceConnection::SOURCE => WoocommerceConnection::query()->exists(),
            ShopifyProductService::SOURCE => ShopifyConnection::query()->exists(),
            default => false,
        };
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if ($this->isStoreManaged($record)) {
            $data = array_diff_key($data, array_flip(self::STORE_FIELDS));
        }
        if (isset($data['name'])) {
            $data['name'] = trim((string) preg_replace('/\s+/', ' ', $data['name']));
        }
        if (array_key_exists('description', $data) && is_string($data['description'])) {
            $data['description'] = trim(preg_replace("/[ \t]+/", ' ', str_replace("\r\n", "\n", $data['description']))) ?: null;
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        } elseif (! $record->exists || array_key_exists('currency', $data)) {
            // New products (or a cleared currency) are priced in the store currency.
            $data['currency'] = app(CheckoutSettingsService::class)->storeCurrency();
        }
        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = (bool) $data['is_active'];
        }
        // A sale price is a discount on the regular price.
        $price = array_key_exists('price', $data) ? $data['price'] : $record->price;
        $sale = array_key_exists('sale_price', $data) ? $data['sale_price'] : $record->sale_price;
        if ($sale !== null && $price !== null && (float) $sale > (float) $price) {
            throw ValidationException::withMessages(['sale_price' => 'The sale price must not be higher than the price.']);
        }
        // Tracked stock decides availability unless the request sets it explicitly.
        if (array_key_exists('stock', $data) && $data['stock'] !== null && ! array_key_exists('availability', $data)) {
            $data['availability'] = (int) $data['stock'] > 0 ? 'in_stock' : 'out_of_stock';
        }
        if (! $record->exists) {
            $data['created_by'] = $request->user()->id;
        }
        // Edited after the last sync: the WhatsApp catalog is out of date until the next sync.
        if ($record->exists && $record->meta_synced_at && $data) {
            $data['meta_synced_at'] = null;
        }

        return $data;
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $product = Product::query()->findOrFail($id);
        if ($this->isStoreManaged($product)) {
            return ApiResponse::error('This product comes from your '.($product->source === ShopifyProductService::SOURCE ? 'Shopify' : 'WooCommerce').' store. Delete it there, or hide it here.', 409);
        }
        if ($business = Business::find(Tenant::idOrFail())) {
            app(ProductCatalogSyncService::class)->remove($business, $product);
        }
        $product->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    /** POST /products/catalog-sync {ids?: uuid[]} — push products to the connected WhatsApp catalog. */
    public function catalogSync(Request $request, ProductCatalogSyncService $sync): JsonResponse
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:500'], 'ids.*' => ['uuid']]);
        $business = Business::findOrFail(Tenant::idOrFail());
        try {
            $result = $sync->sync($business, $data['ids'] ?? null);
        } catch (CatalogSyncException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }
        $message = $result['failed'] === 0
            ? "Synced {$result['synced']} product".($result['synced'] === 1 ? '' : 's').' to your WhatsApp catalog.'
            : "Synced {$result['synced']}, {$result['failed']} need attention.";

        return ApiResponse::success($result, $message);
    }
}
