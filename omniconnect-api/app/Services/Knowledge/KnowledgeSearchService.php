<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeBaseEntry;
use App\Models\KnowledgeChunk;
use Illuminate\Support\Collection;

/**
 * Finds the knowledge that shares the most words with a question. Rare words count more than common ones,
 * and a match in the title counts three times. It matches words, not meaning.
 */
class KnowledgeSearchService
{
    /** Source pieces looked at per question: enough for a large knowledge base without loading all of it. */
    private const CANDIDATES = 400;

    private const MAX_WORDS = 12;

    private const COMMON = ['the', 'and', 'for', 'are', 'you', 'your', 'can', 'how', 'what', 'when', 'where', 'which', 'who', 'why', 'does', 'did', 'have',
        'has', 'had', 'with', 'from', 'this', 'that', 'there', 'they', 'will', 'would', 'could', 'should', 'please', 'about', 'any', 'our', 'was', 'were', 'not', 'but'];

    /**
     * Active questions with their answers, and pieces of sources, best match first. Without a question,
     * or when nothing matches, newest first.
     *
     * @return Collection<int, array{id: string, kind: string, title: string, topic: ?string, content: string, score: float}>
     */
    public function search(?string $query, ?string $knowledgeBaseId = null, bool $matchesOnly = false): Collection
    {
        $words = self::words((string) $query);
        if ($matchesOnly && ! $words) {
            return collect();
        }
        $all = $this->entries($knowledgeBaseId)->concat($this->chunks($words, $knowledgeBaseId))->filter(fn ($i) => $i['content'] !== '')->values();
        $lower = $all->map(fn ($i) => [mb_strtolower($i['title']), mb_strtolower($i['content'])]);
        $weights = [];
        foreach ($words as $word) {
            $in = $lower->filter(fn ($t) => str_contains($t[0], $word) || str_contains($t[1], $word))->count();
            $weights[] = [$word, log(1 + $all->count() / ($in + 0.5))];
        }
        $scored = $all->map(function ($item, $i) use ($lower, $weights) {
            $score = 0.0;
            foreach ($weights as [$word, $weight]) {
                $score += $weight * ((str_contains($lower[$i][0], $word) ? 3 : 0) + min(2, substr_count($lower[$i][1], $word)));
            }

            return $item + ['score' => round($score, 2)];
        });

        // Stable sort: equal scores keep the newest first.
        return ($matchesOnly ? $scored->filter(fn ($i) => $i['score'] > 0) : $scored)->sortByDesc('score')->values();
    }

    public function hasAny(?string $knowledgeBaseId = null): bool
    {
        $base = fn ($q) => $q->when($knowledgeBaseId, fn ($w) => $w->where('knowledge_base_id', $knowledgeBaseId));

        return $base(KnowledgeBaseEntry::query()->where('is_active', true))->exists()
            || $base(KnowledgeChunk::query()->whereHas('source', fn ($s) => $s->where('is_active', true)))->exists();
    }

    private function entries(?string $knowledgeBaseId): Collection
    {
        return KnowledgeBaseEntry::query()
            ->where('knowledge_base_entries.is_active', true)
            ->when($knowledgeBaseId, fn ($q) => $q->where('knowledge_base_entries.knowledge_base_id', $knowledgeBaseId))
            ->leftJoin('knowledge_bases', 'knowledge_bases.id', '=', 'knowledge_base_entries.knowledge_base_id')
            ->leftJoin('knowledge_base_categories', 'knowledge_base_categories.id', '=', 'knowledge_base_entries.category_id')
            ->orderByDesc('knowledge_base_entries.updated_at')->limit(2000)
            ->get(['knowledge_base_entries.id', 'knowledge_base_entries.title', 'knowledge_base_entries.content', 'knowledge_bases.name as kb_name', 'knowledge_base_categories.name as category_name'])
            ->toBase()
            ->map(fn ($e) => [
                'id' => $e->id, 'kind' => 'entry', 'title' => trim((string) $e->title), 'content' => trim((string) $e->content),
                'topic' => implode(' / ', array_filter([trim((string) $e->kb_name), trim((string) $e->category_name)])) ?: null,
            ]);
    }

    private function chunks(array $words, ?string $knowledgeBaseId): Collection
    {
        $q = KnowledgeChunk::query()
            ->join('knowledge_sources', 'knowledge_sources.id', '=', 'knowledge_chunks.knowledge_source_id')
            ->where('knowledge_sources.is_active', true)
            ->when($knowledgeBaseId, fn ($q) => $q->where('knowledge_chunks.knowledge_base_id', $knowledgeBaseId));
        $limit = self::CANDIDATES;
        if ($words && (clone $q)->count() > self::CANDIDATES) {
            $limit *= 5;
            $q->where(function ($w) use ($words) {
                foreach ($words as $word) {
                    $w->orWhere('knowledge_chunks.content', 'like', '%'.$word.'%')->orWhere('knowledge_sources.name', 'like', '%'.$word.'%');
                }
            });
        }

        return $q->orderByDesc('knowledge_sources.updated_at')->orderBy('knowledge_chunks.position')->limit($limit)
            ->get(['knowledge_chunks.id', 'knowledge_chunks.content', 'knowledge_sources.name as source_name'])
            ->toBase()
            ->map(fn ($c) => ['id' => $c->id, 'kind' => 'source', 'title' => (string) $c->source_name, 'content' => (string) $c->content, 'topic' => null]);
    }

    /** Distinct lower-case words of three letters or more, longest first; a plural "s" is dropped so "refunds" finds "refund". @return list<string> */
    public static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, fn ($w) => mb_strlen($w) > 2 && ! in_array($w, self::COMMON, true));
        $words = array_unique(array_map(fn ($w) => preg_match('/^[a-z]{3,}[^s]s$/', $w) ? substr($w, 0, -1) : $w, $words));
        usort($words, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return array_slice($words, 0, self::MAX_WORDS);
    }
}
