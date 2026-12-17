<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Controller;
use App\Models\AiChatbot;
use App\Models\Conversation;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseCategory;
use App\Models\KnowledgeBaseEntry;
use App\Models\KnowledgeSource;
use App\Models\Message;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** /knowledge-bases — business knowledge (Q&A entries grouped by category), also used by the AI agent. */
class KnowledgeBaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $q = KnowledgeBase::query()->withCount(self::counts())->with('categories:id,knowledge_base_id,name');
        if ($search = trim((string) $request->query('search'))) {
            $q->where('name', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($q->orderByDesc('updated_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (KnowledgeBase $kb) => $this->format($kb));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->format(KnowledgeBase::withCount(self::counts())->with('categories:id,knowledge_base_id,name')->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'description' => 'nullable|string|max:2000']);
        $kb = KnowledgeBase::create($data + ['created_by' => $request->user()->id]);

        return ApiResponse::created($this->format($kb->loadCount(self::counts())->load('categories')));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        $kb->update($request->validate(['name' => 'sometimes|string|max:255', 'description' => 'sometimes|nullable|string|max:2000']));

        return ApiResponse::success($this->format($kb->loadCount(self::counts())->load('categories')), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        // An agent without its knowledge base would start reading all of them.
        if ($bot = AiChatbot::where('knowledge_base_id', $kb->id)->value('name')) {
            return ApiResponse::error("The AI agent \"{$bot}\" answers from this knowledge base. Give it another one first.", 422);
        }
        KnowledgeSource::where('knowledge_base_id', $kb->id)->get()->each->delete(); // also removes the stored files
        $kb->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    public function addCategory(Request $request, string $id): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:255']);
        if (KnowledgeBaseCategory::where('knowledge_base_id', $kb->id)->where('name', trim($data['name']))->exists()) {
            throw ValidationException::withMessages(['name' => 'This category already exists.']);
        }
        $cat = KnowledgeBaseCategory::create(['knowledge_base_id' => $kb->id, 'name' => trim($data['name']), 'created_by' => $request->user()->id]);

        return ApiResponse::created(['id' => $cat->id, 'name' => $cat->name, 'knowledge_base_id' => $kb->id]);
    }

    public function removeCategory(string $categoryId): JsonResponse
    {
        $cat = KnowledgeBaseCategory::findOrFail($categoryId);
        DB::transaction(function () use ($cat) {
            KnowledgeBaseEntry::where('category_id', $cat->id)->update(['category_id' => null]);
            $cat->delete();
        });

        return ApiResponse::success(null, 'Category deleted');
    }

    public function entries(Request $request, string $id): JsonResponse
    {
        $request->validate(['category_id' => 'nullable|uuid', 'search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $kb = KnowledgeBase::findOrFail($id);
        $q = KnowledgeBaseEntry::where('knowledge_base_id', $kb->id);
        if ($request->filled('category_id')) {
            $q->where('category_id', $request->query('category_id'));
        }
        if ($search = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('title', 'like', "%{$search}%")->orWhere('content', 'like', "%{$search}%"));
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (KnowledgeBaseEntry $e) => $this->formatEntry($e));
    }

    public function addEntry(Request $request, string $id): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        $data = $request->validate([
            'question' => 'nullable|string|max:255',
            'title' => 'nullable|string|max:255',
            'answer' => 'required_without:content|nullable|string|max:20000',
            'content' => 'nullable|string|max:20000',
            'category_id' => 'nullable|uuid',
            'is_active' => 'sometimes|boolean',
        ]);
        $this->checkCategory($kb, $data['category_id'] ?? null);
        $entry = KnowledgeBaseEntry::create([
            'is_active' => $data['is_active'] ?? true,
            'knowledge_base_id' => $kb->id,
            'category_id' => $data['category_id'] ?? null,
            'title' => $data['question'] ?? $data['title'] ?? null,
            'content' => $data['answer'] ?? $data['content'],
            'source_type' => 'manual',
            'created_by' => $request->user()->id,
        ]);
        $kb->touch();

        return ApiResponse::created($this->formatEntry($entry));
    }

    /** Saves chat messages as knowledge entries (one per message). */
    public function entriesFromMessages(Request $request, string $id): JsonResponse
    {
        $kb = KnowledgeBase::findOrFail($id);
        $data = $request->validate([
            'conversation_id' => 'required|uuid',
            'message_ids' => 'nullable|array|max:100',
            'message_ids.*' => 'uuid',
            'category_id' => 'nullable|uuid',
        ]);
        $this->checkCategory($kb, $data['category_id'] ?? null);
        $c = Conversation::accessibleBy($request->user())->findOrFail($data['conversation_id']);
        $q = Message::with('media')->where('conversation_id', $c->id)->where('type', '!=', 'system');
        $q = ! empty($data['message_ids']) ? $q->whereIn('id', $data['message_ids']) : $q->latest('created_at')->limit(50);
        $created = [];
        foreach ($q->get()->sortBy('created_at') as $m) {
            $content = trim((string) $m->text);
            if ($content === '' && ! $m->media) {
                continue;
            }
            if (KnowledgeBaseEntry::where('knowledge_base_id', $kb->id)->where('source_message_id', $m->id)->exists()) {
                continue;
            }
            $created[] = $this->formatEntry(KnowledgeBaseEntry::create([
                'knowledge_base_id' => $kb->id,
                'category_id' => $data['category_id'] ?? null,
                'title' => mb_substr($content !== '' ? $content : ucfirst($m->type), 0, 120),
                'content' => $content !== '' ? $content : '['.$m->type.']',
                'source_type' => 'message',
                'source_message_id' => $m->id,
                'source_conversation_id' => $c->id,
                'message_type' => $m->type,
                'media_url' => $m->media?->publicUrl(),
                'created_by' => $request->user()->id,
            ]));
        }
        $kb->touch();

        return ApiResponse::created($created, count($created).' entries added');
    }

    public function updateEntry(Request $request, string $entryId): JsonResponse
    {
        $entry = KnowledgeBaseEntry::findOrFail($entryId);
        $data = $request->validate([
            'question' => 'sometimes|nullable|string|max:255',
            'title' => 'sometimes|nullable|string|max:255',
            'answer' => 'sometimes|string|max:20000',
            'content' => 'sometimes|string|max:20000',
            'category_id' => 'sometimes|nullable|uuid',
            'is_active' => 'sometimes|boolean',
        ]);
        if (array_key_exists('category_id', $data)) {
            $this->checkCategory(KnowledgeBase::findOrFail($entry->knowledge_base_id), $data['category_id']);
        }
        $updates = array_filter([
            'title' => array_key_exists('question', $data) ? $data['question'] : ($data['title'] ?? null),
            'content' => $data['answer'] ?? $data['content'] ?? null,
        ], fn ($v) => $v !== null);
        if (array_key_exists('category_id', $data)) {
            $updates['category_id'] = $data['category_id'];
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }
        $entry->update($updates);

        return ApiResponse::success($this->formatEntry($entry), 'Updated');
    }

    public function removeEntry(string $entryId): JsonResponse
    {
        KnowledgeBaseEntry::findOrFail($entryId)->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    private function checkCategory(KnowledgeBase $kb, ?string $categoryId): void
    {
        if ($categoryId && ! KnowledgeBaseCategory::where('knowledge_base_id', $kb->id)->where('id', $categoryId)->exists()) {
            throw ValidationException::withMessages(['category_id' => 'The category does not belong to this knowledge base.']);
        }
    }

    /** Entry totals: all entries, and the active ones the AI agent reads. */
    private static function counts(): array
    {
        return ['entries', 'sources', 'entries as active_entries_count' => fn ($q) => $q->where('is_active', true)];
    }

    private function format(KnowledgeBase $kb): array
    {
        return [
            'id' => $kb->id,
            'name' => $kb->name,
            'description' => $kb->description,
            'entries_count' => (int) ($kb->entries_count ?? 0),
            'active_entries_count' => (int) ($kb->active_entries_count ?? 0),
            'sources_count' => (int) ($kb->sources_count ?? 0),
            'categories' => $kb->relationLoaded('categories') ? $kb->categories->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()->all() : [],
            'created_at' => $kb->created_at?->toIso8601String(),
            'updated_at' => $kb->updated_at?->toIso8601String(),
        ];
    }

    private function formatEntry(KnowledgeBaseEntry $e): array
    {
        return [
            'id' => $e->id,
            'knowledge_base_id' => $e->knowledge_base_id,
            'category_id' => $e->category_id,
            'question' => $e->title,
            'title' => $e->title,
            'answer' => $e->content,
            'content' => $e->content,
            'is_active' => (bool) ($e->is_active ?? true),
            'source_type' => $e->source_type,
            'source_message_id' => $e->source_message_id,
            'source_conversation_id' => $e->source_conversation_id,
            'message_type' => $e->message_type,
            'media_url' => $e->media_url,
            'created_at' => $e->created_at?->toIso8601String(),
            'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }
}
