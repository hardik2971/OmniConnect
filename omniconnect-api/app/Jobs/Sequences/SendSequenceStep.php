<?php

namespace App\Jobs\Sequences;

use App\Services\Sequences\SequenceEngine;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Sends one sequence step for one recipient; dispatched with a delay until the step is due. */
class SendSequenceStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public string $businessId, public string $sequenceRecipientId, public string $sequenceStepId) {}

    public function handle(SequenceEngine $engine): void
    {
        Tenant::run($this->businessId, fn () => $engine->processStep($this->sequenceRecipientId, $this->sequenceStepId));
    }
}
