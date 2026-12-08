<?php

namespace App\Console\Commands\Commerce;

use App\Services\Commerce\CatalogCheckoutService;
use Illuminate\Console\Command;

class FlushGatedCheckouts extends Command
{
    protected $signature = 'orders:flush-gated-checkouts {--older-than=12 : Seconds a gated checkout may wait for its confirmation delivery}';

    protected $description = 'Release catalog checkouts stuck waiting on their order_placed delivery status, and capture finished chatbot addresses';

    public function handle(CatalogCheckoutService $service): int
    {
        $count = $service->flushStaleGated((int) $this->option('older-than'));
        $this->info("Released {$count} gated checkout(s).");

        return self::SUCCESS;
    }
}
