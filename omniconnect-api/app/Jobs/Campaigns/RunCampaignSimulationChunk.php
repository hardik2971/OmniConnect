<?php

namespace App\Jobs\Campaigns;

use App\Services\Campaigns\CampaignSimulationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** One chunk of a campaign dispatch simulation (no sends, no tenant writes). */
class RunCampaignSimulationChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $runId, public int $count, public int $chunkIndex, public int $chunkCount) {}

    public function handle(CampaignSimulationService $simulations): void
    {
        $simulations->processChunk($this->runId, $this->count, $this->chunkIndex, $this->chunkCount);
    }
}
