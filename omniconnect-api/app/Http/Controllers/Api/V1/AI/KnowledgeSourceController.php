<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Http\Controllers\Controller;
use App\Jobs\Knowledge\IndexKnowledgeSource;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeSource;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleSheetsService;
use App\Services\Knowledge\KnowledgeSearchService;
use App\Services\Knowledge\TextExtractor;
use App\Support\ApiResponse;
use App\Support\SafeUrlFetcher;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /knowledge-bases/{id}/sources — files, web pages and Google Sheets the AI agents answer from — and the search test. */
class KnowledgeSourceController extends Controller
{
    private const MAX_PER_BASE = 100;

    public function index(Request $request, string $id): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $q = KnowledgeSource::query()->where('knowledge_base_id', KnowledgeBase::findOrFail($id)->id);
        if ($search = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('location', 'like', "%{$search}%"));
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate((int) $request->query('per_page', 20)), 'OK', $this->format(...));
    }

    public function store(Request $request, string $id, SafeUrlFetcher $fetcher): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        $data = $request->validate([
            'type' => ['required', Rule::in(['file', 'url', 'google_sheet'])],
            'name' => 'nullable|string|max:255',
            'file' => 'required_if:type,file|file|max:10240',
            'url' => 'required_if:type,url,google_sheet|nullable|string|max:2000',
            'sheet_name' => 'nullable|string|max:100',
        ]);
        if (KnowledgeSource::where('knowledge_base_id', $kb->id)->count() >= self::MAX_PER_BASE) {
            throw ValidationException::withMessages(['type' => 'A knowledge base can have up to '.self::MAX_PER_BASE.' sources.']);
        }

        $path = null;
        $location = trim((string) ($data['url'] ?? ''));
        if ($data['type'] === 'file') {
            $file = $request->file('file');
            $location = mb_substr($file->getClientOriginalName(), 0, 255);
            $extension = strtolower($file->getClientOriginalExtension());
            if (! in_array($extension, TextExtractor::extensions(), true)) {
                throw ValidationException::withMessages(['file' => $extension === 'pdf'
                    ? 'PDF files can\'t be read on this server yet. Save the file as Word or text and upload that.'
                    : 'Choose a file of one of these types: '.implode(', ', TextExtractor::extensions()).'.']);
            }
            $path = $file->store('knowledge/'.Tenant::idOrFail(), KnowledgeSource::DISK);
            if (! $path) {
                throw ValidationException::withMessages(['file' => 'The file could not be stored.']);
            }
        } else {
            try {
                $data['type'] === 'url' ? $fetcher->check($location) : GoogleSheetsService::parseSpreadsheetId($location);
            } catch (\InvalidArgumentException|ConnectorException $e) {
                throw ValidationException::withMessages(['url' => $e->getMessage()]);
            }
        }

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id, 'created_by' => $request->user()->id, 'type' => $data['type'], 'location' => $location, 'path' => $path,
            'name' => trim((string) ($data['name'] ?? '')) ?: mb_substr($location, 0, 255), 'sheet_name' => $data['sheet_name'] ?? null,
        ]);
        $kb->touch();
        IndexKnowledgeSource::dispatch($source->business_id, $source->id);

        return ApiResponse::created($this->format($source->fresh()), 'Source added');
    }

    public function update(Request $request, string $sourceId): JsonResponse
    {
        $source = KnowledgeSource::findOrFail($sourceId);
        $source->update($request->validate(['name' => 'sometimes|required|string|max:255', 'is_active' => 'sometimes|boolean']));

        return ApiResponse::success($this->format($source), 'Updated');
    }

    public function reindex(string $sourceId): JsonResponse
    {
        $source = KnowledgeSource::findOrFail($sourceId);
        $source->update(['status' => 'pending', 'error' => null]);
        IndexKnowledgeSource::dispatch($source->business_id, $source->id);

        return ApiResponse::success($this->format($source->fresh()), 'Reading the source again');
    }

    /** The text as the agents see it. */
    public function chunks(Request $request, string $sourceId): JsonResponse
    {
        return ApiResponse::paginated(KnowledgeSource::findOrFail($sourceId)->chunks()->paginate(20), 'OK',
            fn ($c) => ['id' => $c->id, 'position' => $c->position, 'content' => $c->content]);
    }

    public function destroy(string $sourceId): JsonResponse
    {
        KnowledgeSource::findOrFail($sourceId)->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    /** Which knowledge a question finds. */
    public function query(Request $request, string $id, KnowledgeSearchService $search): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        $data = $request->validate(['query' => 'required|string|max:500', 'limit' => 'nullable|integer|between:1,20']);
        $found = $search->search($data['query'], $kb->id, matchesOnly: true)->take((int) ($data['limit'] ?? 5))
            ->map(fn ($i) => ['content' => mb_substr($i['content'], 0, 2000)] + $i)->values();

        return ApiResponse::success($found);
    }

    private function format(KnowledgeSource $s): array
    {
        return [
            'id' => $s->id, 'knowledge_base_id' => $s->knowledge_base_id, 'type' => $s->type, 'name' => $s->name, 'location' => $s->location,
            'sheet_name' => $s->sheet_name, 'status' => $s->status, 'error' => $s->error, 'chunks_count' => (int) $s->chunks_count,
            'is_active' => $s->is_active, 'indexed_at' => $s->indexed_at?->toIso8601String(), 'created_at' => $s->created_at?->toIso8601String(),
        ];
    }
}
