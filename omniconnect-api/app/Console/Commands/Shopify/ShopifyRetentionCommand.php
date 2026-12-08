<?php

namespace App\Console\Commands\Shopify;

use App\Services\Shopify\ShopifyRetentionService;
use Illuminate\Console\Command;

class ShopifyRetentionCommand extends Command
{
    protected $signature = 'shopify:retention';

    protected $description = 'Purge Shopify customer records past retention, stale unclaimed stores, and renew expiring Shopify refresh tokens';

    public function handle(ShopifyRetentionService $service): int
    {
        foreach ($service->run() as $key => $count) {
            $this->line("{$key}: {$count}");
        }

        return self::SUCCESS;
    }
}
