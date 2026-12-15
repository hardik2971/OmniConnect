<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleSheetsService;
use App\Support\SafeUrlFetcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Reads a knowledge source and stores its text in pieces the AI agents can search. */
class KnowledgeIndexer
{
    public const CHUNK_CHARS = 1200;

    public const MAX_CHUNKS = 1000;

    public function __construct(private TextExtractor $extractor, private SafeUrlFetcher $fetcher) {}

    public function index(KnowledgeSource $source): void
    {
        try {
            [$title, $text] = $this->read($source);
            $chunks = self::split($text);
            if (! $chunks) {
                throw new \InvalidArgumentException('No text was found here.');
            }
        } catch (\Throwable $e) {
            $known = $e instanceof \InvalidArgumentException || $e instanceof ConnectorException;
            if (! $known) {
                Log::warning('[knowledge] source could not be read', ['source_id' => $source->id, 'error' => $e->getMessage()]);
            }
            // The text from the last good read stays in use.
            $source->update(['status' => 'failed', 'error' => match (true) {
                $known => $e->getMessage(),
                $e instanceof ConnectionException => 'The website did not answer.',
                default => 'This source could not be read.',
            }]);

            return;
        }

        DB::transaction(function () use ($source, $chunks, $title) {
            KnowledgeChunk::where('knowledge_source_id', $source->id)->delete();
            $now = now();
            foreach (array_chunk($chunks, 200, true) as $part) {
                KnowledgeChunk::insert(array_map(fn ($position, $content) => [
                    'id' => (string) Str::uuid(), 'business_id' => $source->business_id, 'knowledge_base_id' => $source->knowledge_base_id,
                    'knowledge_source_id' => $source->id, 'position' => $position, 'content' => $content, 'created_at' => $now, 'updated_at' => $now,
                ], array_keys($part), $part));
            }
            $source->update([
                'status' => 'indexed', 'error' => null, 'chunks_count' => count($chunks), 'indexed_at' => $now,
                'name' => $title && $source->name === mb_substr($source->location, 0, 255) ? mb_substr($title, 0, 255) : $source->name,
            ]);
        });
    }

    /** @return array{0: ?string, 1: string} title and text */
    private function read(KnowledgeSource $source): array
    {
        if ($source->type === 'file') {
            $bytes = Storage::disk(KnowledgeSource::DISK)->get((string) $source->path);
            if ($bytes === null) {
                throw new \InvalidArgumentException('The file is no longer stored. Upload it again.');
            }

            return [null, $this->extractor->file($bytes, strtolower(pathinfo($source->location, PATHINFO_EXTENSION)))];
        }
        if ($source->type === 'google_sheet') {
            $sheets = app(GoogleSheetsService::class);
            $meta = $sheets->metadata($source->business_id, $source->location);
            $tab = $source->sheet_name ?: ($meta['tabs'][0]['title'] ?? 'Sheet1');
            $rows = $sheets->read($source->business_id, $source->location, GoogleSheetsService::quoteSheetName($tab))['values'];

            return [$meta['title'], $this->extractor->rows($rows)];
        }

        $response = $this->fetcher->get($source->location, headers: ['Accept' => 'text/html,text/plain']);
        if ($response->failed()) {
            throw new \InvalidArgumentException('The website answered with an error ('.$response->status().').');
        }
        $type = strtolower((string) $response->header('Content-Type'));
        if (str_contains($type, 'text/plain')) {
            return [null, $this->extractor->file($response->body(), 'txt')];
        }
        if ($type !== '' && ! str_contains($type, 'html')) {
            throw new \InvalidArgumentException('This address is not a web page. Download the file and upload it instead.');
        }
        $page = $this->extractor->html($response->body());

        return [$page['title'], $page['text']];
    }

    /** Pieces of at most CHUNK_CHARS, cut between paragraphs, then lines, then words. @return list<string> */
    public static function split(string $text): array
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace(['/[ \t]+/u', '/ ?\n ?/u', '/\n{3,}/u'], [' ', "\n", "\n\n"], $text) ?? '';
        $chunks = [];
        $current = '';
        foreach (preg_split('/\n\n+/u', trim($text)) ?: [] as $paragraph) {
            foreach (self::pieces($paragraph) as $piece) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 2 > self::CHUNK_CHARS) {
                    $chunks[] = $current;
                    $current = '';
                }
                $current .= ($current === '' ? '' : "\n\n").$piece;
            }
            if (count($chunks) >= self::MAX_CHUNKS) {
                break;
            }
        }
        $chunks[] = $current;

        return array_slice(array_values(array_filter(array_map('trim', $chunks), fn ($c) => $c !== '')), 0, self::MAX_CHUNKS);
    }

    /** A paragraph that is too long, cut at the last line end or space that fits. @return list<string> */
    private static function pieces(string $paragraph): array
    {
        $out = [];
        while (mb_strlen($paragraph) > self::CHUNK_CHARS) {
            $part = mb_substr($paragraph, 0, self::CHUNK_CHARS);
            $cut = max((int) mb_strrpos($part, "\n"), (int) mb_strrpos($part, ' '));
            $cut = $cut > self::CHUNK_CHARS / 2 ? $cut : self::CHUNK_CHARS;
            $out[] = trim(mb_substr($paragraph, 0, $cut));
            $paragraph = trim(mb_substr($paragraph, $cut));
        }
        $out[] = $paragraph;

        return $out;
    }
}
