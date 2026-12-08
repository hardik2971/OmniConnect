<?php

namespace App\Services\Campaigns;

use App\Jobs\Campaigns\RunCampaignSimulationChunk;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Campaign dispatch simulation (port of campaign-simulation.service): walks the real chunking and
 * pacing path — chunks of 70, chunk N delayed N seconds, the same queue — over synthetic recipients
 * and stops exactly where the dispatcher would call Meta. Nothing is sent and nothing is written to
 * tenant tables; run state lives in the cache so web and queue workers share it.
 */
class CampaignSimulationService
{
    public const MAX_CONTACTS = 50000;

    public const DEFAULT_CONTACTS = 1000;

    public const RUN_HISTORY = 20;

    public const COUNTRY_CODE = '91';

    public const NUMBER_BASE = 1000000000;

    private const TTL_SECONDS = 86400;

    private const INDEX_KEY = 'campaign_simulation:runs';

    public function overview(): array
    {
        return [
            'chunk_size' => CampaignDispatcher::chunkSize(),
            'max_contacts' => self::MAX_CONTACTS,
            'default_contacts' => self::DEFAULT_CONTACTS,
            'runs' => collect(Cache::get(self::INDEX_KEY, []))->reverse()->map(fn ($id) => $this->get($id))->filter()->values()->all(),
        ];
    }

    public function start(int $count): array
    {
        $id = (string) Str::uuid();
        $chunkSize = CampaignDispatcher::chunkSize();
        $chunkCount = (int) ceil($count / $chunkSize);

        $run = [
            'id' => $id,
            'status' => 'queued',
            'requested_count' => $count,
            'queue' => 'campaign_simulation_'.substr($id, 0, 8),
            'chunk_size' => $chunkSize,
            'chunk_count' => $chunkCount,
            'chunks_consumed' => 0,
            'dispatched' => 0,
            'meta_calls_reached' => 0,
            'skipped_invalid_phone' => 0,
            'failed_before_meta' => 0,
            'timeline' => [],
            'queued_at' => now()->toIso8601String(),
            'started_at' => null,
            'completed_at' => null,
            'duration_ms' => null,
            'error' => null,
        ];
        $this->put($run);

        $index = Cache::get(self::INDEX_KEY, []);
        $index[] = $id;
        while (count($index) > self::RUN_HISTORY) {
            Cache::forget($this->key(array_shift($index)));
        }
        Cache::put(self::INDEX_KEY, $index, self::TTL_SECONDS);

        try {
            for ($i = 0; $i < $chunkCount; $i++) {
                $job = new RunCampaignSimulationChunk($id, min($chunkSize, $count - $i * $chunkSize), $i, $chunkCount);
                dispatch($i > 0 ? $job->delay(now()->addSeconds($i)) : $job);
            }
        } catch (\Throwable $e) {
            $this->mutate($id, function (array $r) use ($e) {
                $r['status'] = 'failed';
                $r['error'] = $e->getMessage() ?: 'Failed to queue the simulation jobs.';
                $r['completed_at'] = now()->toIso8601String();

                return $r;
            });
            Log::error('Campaign simulation publish failed.', ['run_id' => $id, 'error' => $e->getMessage()]);
        }

        return $this->get($id);
    }

    public function get(string $id): ?array
    {
        $run = Cache::get($this->key($id));
        if (! $run) {
            return null;
        }
        $timeline = $run['timeline'] ?? [];
        $last = $timeline ? max(array_keys($timeline)) : -1;
        $run['per_second'] = $last >= 0 ? array_map(fn ($s) => (int) ($timeline[$s] ?? 0), range(0, $last)) : [];
        unset($run['timeline']);

        return $run;
    }

    /** Worker: one chunk, mirroring the real recipient path up to (excluding) the Meta call. */
    public function processChunk(string $runId, int $count, int $chunkIndex, int $chunkCount): void
    {
        $this->mutate($runId, function (array $run) use ($count, $chunkIndex, $chunkCount) {
            if ($run['status'] === 'queued') {
                $run['status'] = 'running';
                $run['started_at'] = now()->toIso8601String();
            }
            $startedMs = strtotime($run['started_at']) * 1000;
            $first = $chunkIndex * (int) $run['chunk_size'];
            for ($i = 0; $i < $count; $i++) {
                try {
                    $to = AudienceResolver::normalizeNumber(self::COUNTRY_CODE.(self::NUMBER_BASE + $first + $i));
                    if ($to === null) {
                        $run['skipped_invalid_phone']++;

                        continue;
                    }
                    // THE BOUNDARY: this is where a real send would hand its payload to Meta.
                    $run['meta_calls_reached']++;
                    $second = (int) floor((microtime(true) * 1000 - $startedMs) / 1000);
                    $run['timeline'][$second] = ($run['timeline'][$second] ?? 0) + 1;
                } catch (\Throwable) {
                    $run['failed_before_meta']++;
                }
            }
            $run['chunks_consumed']++;
            $run['dispatched'] += $count;
            if ($run['chunks_consumed'] >= $chunkCount) {
                $run['status'] = 'completed';
                $run['completed_at'] = now()->toIso8601String();
                $run['duration_ms'] = (int) round(microtime(true) * 1000 - $startedMs);
            }

            return $run;
        });
    }

    private function mutate(string $id, callable $fn): void
    {
        Cache::lock('campaign_simulation:lock:'.$id, 10)->block(10, function () use ($id, $fn) {
            $run = Cache::get($this->key($id));
            if ($run) {
                $this->put($fn($run));
            }
        });
    }

    private function put(array $run): void
    {
        Cache::put($this->key($run['id']), $run, self::TTL_SECONDS);
    }

    private function key(string $id): string
    {
        return 'campaign_simulation:run:'.$id;
    }
}
