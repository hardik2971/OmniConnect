<?php

namespace App\Jobs\Automation;

use App\Services\Rules\CustomerUnresponsiveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delayed "customer is unresponsive" follow-up. The payload is only a pointer: the DB row's
 * status is the source of truth and the service re-validates everything before acting.
 */
class ProcessCustomerUnresponsiveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One-time semantics — never retried. */
    public int $tries = 1;

    public function __construct(public string $jobId, public string $businessId) {}

    public function handle(CustomerUnresponsiveService $service): void
    {
        $service->process($this->jobId);
    }
}
