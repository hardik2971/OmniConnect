<?php

namespace App\Jobs\Calling;

use App\Models\Call;
use App\Services\Calling\CallTranscriber;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TranscribeCall implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    /** @param  array<string, string>  $files  speaker => path on the private disk */
    public function __construct(public string $businessId, public string $callId, public array $files) {}

    public function handle(CallTranscriber $transcriber): void
    {
        Tenant::run($this->businessId, function () use ($transcriber) {
            $call = Call::find($this->callId);
            try {
                if ($call) {
                    $lines = $transcriber->run($call, array_map(fn ($p) => Storage::disk('local')->path($p), $this->files));
                    $call->update(['transcript' => $lines, 'transcript_status' => 'ready', 'transcript_error' => null]);
                }
            } catch (\Throwable $e) {
                Log::warning('Call could not be written out', ['call_id' => $this->callId, 'error' => $e->getMessage()]);
                $this->failed($e);
            } finally {
                Storage::disk('local')->delete(array_values($this->files)); // the sound is never kept
            }
        });
    }

    public function failed(?\Throwable $e): void
    {
        Storage::disk('local')->delete(array_values($this->files));
        Tenant::run($this->businessId, fn () => Call::whereKey($this->callId)->where('transcript_status', 'working')
            ->update(['transcript_status' => 'failed', 'transcript_error' => 'The call could not be written out.']));
    }
}
