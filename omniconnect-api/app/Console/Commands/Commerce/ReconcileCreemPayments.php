<?php

namespace App\Console\Commands\Commerce;

use App\Services\Payments\CreemReconcileService;
use Illuminate\Console\Command;

class ReconcileCreemPayments extends Command
{
    protected $signature = 'payments:reconcile-creem';

    protected $description = 'Reconcile active merchant Creem payment requests and re-process stale webhook rows';

    public function handle(CreemReconcileService $service): int
    {
        $result = $service->tick();
        $this->info("Reconciled {$result['requests']} request(s), re-processed {$result['webhooks']} webhook(s).");

        return self::SUCCESS;
    }
}
