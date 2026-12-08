<?php

namespace App\Services\Bot;

use App\Models\ChatbotTemplate;

/** Global chatbot-template library (not business-scoped). */
class ChatbotTemplateService
{
    /**
     * Filters: language (exact), search (name/description), industry (JSON array — matched in PHP;
     * a template tagged "All industries" matches every industry). Ordered by sort_order, name.
     */
    public function list(array $filters): array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $rows = ChatbotTemplate::query()
            ->when(! empty($filters['language']), fn ($q) => $q->where('language', $filters['language']))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%")))
            ->orderBy('sort_order')->orderBy('name')
            ->get();

        $industry = ! empty($filters['industry']) && $filters['industry'] !== 'all' ? mb_strtolower(trim($filters['industry'])) : null;
        if ($industry !== null) {
            $rows = $rows->filter(fn (ChatbotTemplate $t) => collect($t->industry ?? [])->contains(function ($tag) use ($industry) {
                $tag = mb_strtolower(trim((string) $tag));

                return $tag === 'all industries' || str_contains($tag, $industry);
            }));
        }

        return $rows->values()->all();
    }
}
