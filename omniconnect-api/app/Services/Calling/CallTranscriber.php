<?php

namespace App\Services\Calling;

use App\Models\Call;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Writes out a recorded WhatsApp call. Each side is recorded on its own, so it's always clear who said what. */
class CallTranscriber
{
    /** The transcription service: OpenAI, or any service with the same interface. */
    public static function key(): ?string
    {
        // OPENAI_API_KEY may belong to another provider that can't transcribe; then a key of its own is needed.
        return config('services.openai.transcription_key') ?: (config('services.openai.base_url') ? null : config('services.openai.key'));
    }

    /** @param  array<string, string>  $files  speaker (agent|customer) => absolute path */
    public function run(Call $call, array $files): array
    {
        $responses = Http::pool(fn (Pool $pool) => collect($files)->map(fn ($path, $speaker) => $pool->as($speaker)->withToken(self::key())->acceptJson()->timeout(75)
            ->attach('file', file_get_contents($path), 'call.'.pathinfo($path, PATHINFO_EXTENSION))
            ->post('https://api.openai.com/v1/audio/transcriptions', [
                'model' => config('services.openai.transcription_model'), 'response_format' => 'verbose_json',
            ]))->all());

        $lines = [];
        foreach ($responses as $speaker => $r) {
            if (! $r instanceof Response || ! $r->successful()) {
                throw new \RuntimeException($r instanceof Response ? (string) ($r->json('error.message') ?? 'HTTP '.$r->status()) : 'The transcription service could not be reached.');
            }
            foreach ($r->json('segments') ?? [] as $s) {
                $text = trim((string) ($s['text'] ?? ''));
                // The service makes up words for silence; it says how sure it is.
                if ($text !== '' && (float) ($s['no_speech_prob'] ?? 0) < 0.6) {
                    $lines[] = ['speaker' => $speaker, 'at' => (int) round((float) ($s['start'] ?? 0)), 'text' => $text];
                }
            }
        }
        usort($lines, fn ($a, $b) => $a['at'] <=> $b['at']);

        $joined = [];
        foreach ($lines as $l) {
            $last = count($joined) - 1;
            if ($last >= 0 && $joined[$last]['speaker'] === $l['speaker']) {
                $joined[$last]['text'] .= ' '.$l['text'];
            } else {
                $joined[] = $l;
            }
        }

        return $joined;
    }
}
