<?php

namespace App\Http\Controllers\Api\V1\Templates;

use App\Http\Controllers\Controller;
use App\Models\TemplateCatalog;
use App\Services\WhatsApp\TemplateService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** /template-catalog — ready-made template library (global, seeded by CoreSeeder). */
class TemplateCatalogController extends Controller
{
    public function __construct(private TemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'industry' => 'nullable|string|max:60',
            'category' => 'nullable|string|max:24',
            'language' => 'nullable|string|max:10',
            'search' => 'nullable|string|max:100',
            'top' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $q = TemplateCatalog::query();
        if ($request->filled('industry') && $request->query('industry') !== 'all') {
            $q->where('industry', $request->query('industry'));
        }
        if ($request->filled('category')) {
            $q->where('category', strtoupper($request->query('category')));
        }
        if ($request->filled('language')) {
            $q->where('language', strtoupper($request->query('language')));
        }
        if ($request->boolean('top')) {
            $q->where('is_top', true);
        }
        if ($search = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('body', 'like', "%{$search}%"));
        }
        $q->orderByDesc('is_top')->orderBy('sort_order')->orderBy('name');

        return ApiResponse::paginated($q->paginate(min(max((int) $request->query('per_page', 24), 1), 100)), 'OK', fn (TemplateCatalog $t) => $this->format($t));
    }

    public function industries(): JsonResponse
    {
        $rows = TemplateCatalog::query()->selectRaw('industry, COUNT(*) as total')->groupBy('industry')->orderBy('industry')->get()
            ->map(fn ($r) => ['id' => $r->industry, 'name' => Str::headline($r->industry), 'count' => (int) $r->total])->values();

        return ApiResponse::success($rows);
    }

    public function show(string $id): JsonResponse
    {
        $t = TemplateCatalog::where('id', $id)->orWhere('slug', $id)->firstOrFail();

        return ApiResponse::success($this->format($t));
    }

    private function format(TemplateCatalog $t): array
    {
        return [
            'id' => $t->id,
            'slug' => $t->slug,
            'name' => $t->name,
            'industry' => $t->industry,
            'category' => $t->category,
            'language' => strtolower($t->language),
            'description' => Str::limit(preg_replace('/\s+/', ' ', $t->body), 140),
            'header' => $t->header,
            'body' => $t->body,
            'footer' => $t->footer,
            'buttons' => $t->buttons ?? [],
            'samples' => $t->samples ?? (object) [],
            'components' => $this->templates->catalogComponents($t),
            'is_top' => (bool) $t->is_top,
            'is_new' => (bool) $t->is_new,
        ];
    }
}
