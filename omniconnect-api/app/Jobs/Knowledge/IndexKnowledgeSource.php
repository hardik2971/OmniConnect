<?php

namespace App\Jobs\Knowledge;

use App\Models\KnowledgeSource;
use App\Services\Knowledge\KnowledgeIndexer;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IndexKnowledgeSource implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $businessId, public string $sourceId) {}

    public function handle(KnowledgeIndexer $indexer): void
    {
        Tenant::run($this->businessId, function () use ($indexer) {
            if ($source = KnowledgeSource::query()->find($this->sourceId)) {
                $indexer->index($source);
            }
        });
    }

    /** The worker was stopped (memory, time): don't leave the source waiting for ever. */
    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->businessId, fn () => KnowledgeSource::query()->whereKey($this->sourceId)->where('status', 'pending')
            ->update(['status' => 'failed', 'error' => 'This source took too long to read. Try a smaller file.']));
    }
}
