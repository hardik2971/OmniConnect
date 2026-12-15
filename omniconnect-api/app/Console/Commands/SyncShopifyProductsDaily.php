<?php

namespace App\Console\Commands;

use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyProductService;
use App\Support\Tenant;
use Illuminate\Console\Command;

class SyncShopifyProductsDaily extends Command
{
    protected $signature = 'shopify:sync-products';

    protected $description = 'Refresh the products of Shopify stores whose owner copied them once';

    public function handle(ShopifyProductService $products): int
    {
        ShopifyConnection::withoutGlobalScope('business')->whereNotNull('business_id')->whereNotNull('products_synced_at')->each(
            fn (ShopifyConnection $c) => rescue(fn () => Tenant::run($c->business_id, fn () => $products->start($c)), report: false));

        return self::SUCCESS;
    }
}
