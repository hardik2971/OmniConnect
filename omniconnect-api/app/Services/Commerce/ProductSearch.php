<?php

namespace App\Services\Commerce;

use App\Models\Product;
use App\Services\Knowledge\KnowledgeSearchService;
use Illuminate\Support\Collection;

/** Finds products on sale by the words of a customer's message. The best matches come first. */
class ProductSearch
{
    /** @return Collection<int, Product> */
    public function find(string $query, int $limit): Collection
    {
        $words = KnowledgeSearchService::words($query);
        if (! $words) {
            return collect();
        }
        $matches = Product::query()->where('is_active', true)->where(function ($q) use ($words) {
            foreach ($words as $w) {
                $q->orWhere('name', 'like', "%{$w}%")->orWhere('sku', 'like', "%{$w}%")->orWhere('description', 'like', "%{$w}%");
            }
        })->limit(200)->get();
        $score = fn (Product $p) => collect($words)->sum(fn ($w) => (str_contains(mb_strtolower($p->name.' '.$p->sku), $w) ? 3 : 0)
            + (str_contains(mb_strtolower((string) $p->description), $w) ? 1 : 0));

        return $matches->sortByDesc($score)->take($limit)->values();
    }

    public static function inStock(Product $p): bool
    {
        return $p->availability !== 'out_of_stock' && ($p->stock === null || $p->stock > 0);
    }
}
