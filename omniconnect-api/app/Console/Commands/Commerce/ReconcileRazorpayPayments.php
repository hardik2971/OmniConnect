<?php

namespace App\Console\Commands\Commerce;

use App\Services\Payments\RazorpayReconcileService;
use Illuminate\Console\Command;

class ReconcileRazorpayPayments extends Command
{
    protected $signature = 'payments:reconcile-razorpay';

    protected $description = 'Reconcile active merchant Razorpay payment requests and re-process stale webhook rows';

    public function handle(RazorpayReconcileService $service): int
    {
        $result = $service->tick();
        $this->info("Reconciled {$result['requests']} request(s), re-processed {$result['webhooks']} webhook(s).");

        return self::SUCCESS;
    }
}
