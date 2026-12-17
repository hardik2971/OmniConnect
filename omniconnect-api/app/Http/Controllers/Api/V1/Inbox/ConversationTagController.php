<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\ConversationTagLink;
use App\Models\Tag;
use App\Services\Inbox\ConversationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * /conversation-tags — individual tag links on conversations (conversation_tag rows). Each row carries the
 * tag's name/color so it can be rendered directly. Filter with ?conversation_id / ?tag_id.
 */
class ConversationTagController extends Controller
{
    public function __construct(private ConversationService $conversations) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['conversation_id' => 'nullable|uuid', 'tag_id' => 'nullable|uuid', 'search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $this->backfillIds();
        $q = $this->scoped()->with('tag:id,name,color');
        if ($request->filled('conversation_id')) {
            $q->where('conversation_tag.conversation_id', $request->query('conversation_id'));
        }
        if ($request->filled('tag_id')) {
            $q->where('conversation_tag.tag_id', $request->query('tag_id'));
        }
        if ($search = trim((string) $request->query('search'))) {
            $q->whereHas('tag', fn ($t) => $t->where('name', 'like', "%{$search}%"));
        }

        return ApiResponse::paginated($q->orderByDesc('conversation_tag.created_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (ConversationTagLink $l) => $this->format($l));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->format($this->scoped()->with('tag:id,name,color')->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => 'required|uuid',
            'tag_id' => 'required_without:name|nullable|uuid',
            'name' => 'required_without:tag_id|nullable|string|max:100',
            'color' => 'nullable|string|max:16',
        ]);
        $c = Conversation::accessibleBy($request->user())->findOrFail($data['conversation_id']);
        $tag = $this->resolveTag($data, $request);
        if (ConversationTagLink::where('conversation_id', $c->id)->where('tag_id', $tag->id)->exists()) {
            throw ValidationException::withMessages(['tag_id' => 'This tag is already on the conversation.']);
        }
        $link = ConversationTagLink::create(['conversation_id' => $c->id, 'tag_id' => $tag->id]);
        $this->conversations->broadcast($c);

        return ApiResponse::created($this->format($link->load('tag:id,name,color')));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'tag_id' => 'required_without:name|nullable|uuid',
            'name' => 'required_without:tag_id|nullable|string|max:100',
            'color' => 'nullable|string|max:16',
        ]);
        $link = $this->scoped()->findOrFail($id);
        $tag = $this->resolveTag($data, $request);
        if ($tag->id !== $link->tag_id) {
            if (ConversationTagLink::where('conversation_id', $link->conversation_id)->where('tag_id', $tag->id)->exists()) {
                throw ValidationException::withMessages(['tag_id' => 'This tag is already on the conversation.']);
            }
            DB::table('conversation_tag')->where('id', $link->id)->update(['tag_id' => $tag->id, 'updated_at' => now()]);
        }
        $this->conversations->broadcast(Conversation::findOrFail($link->conversation_id));

        return ApiResponse::success($this->format($this->scoped()->with('tag:id,name,color')->findOrFail($id)), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        $link = $this->scoped()->findOrFail($id);
        DB::table('conversation_tag')->where('id', $link->id)->delete();
        $this->conversations->broadcast(Conversation::findOrFail($link->conversation_id));

        return ApiResponse::success(null, 'Deleted');
    }

    private function format(ConversationTagLink $l): array
    {
        return [
            'id' => $l->id,
            'conversation_id' => $l->conversation_id,
            'tag_id' => $l->tag_id,
            'name' => $l->tag?->name,
            'color' => $l->tag?->color,
            'created_at' => $l->created_at ? Carbon::parse($l->created_at)->toIso8601String() : null,
        ];
    }

    /** Links of conversations in the active business (the pivot has no business_id of its own). */
    private function scoped()
    {
        return ConversationTagLink::query()->select('conversation_tag.*')
            ->whereIn('conversation_tag.conversation_id', Conversation::query()->accessibleBy(request()->user())->select('conversations.id'));
    }

    private function resolveTag(array $data, Request $request): Tag
    {
        if (! empty($data['tag_id'])) {
            return Tag::findOrFail($data['tag_id']);
        }
        $name = trim((string) $data['name']);

        return Tag::where('name', $name)->first()
            ?? Tag::create(['name' => mb_substr($name, 0, 100), 'color' => $data['color'] ?? null, 'created_by' => $request->user()->id]);
    }

    /** Rows attached through sync() before ids existed get one lazily. */
    private function backfillIds(): void
    {
        DB::table('conversation_tag')->whereNull('id')->whereIn('conversation_id', Conversation::query()->select('id'))->limit(1000)->get()
            ->each(fn ($row) => DB::table('conversation_tag')->where('conversation_id', $row->conversation_id)->where('tag_id', $row->tag_id)
                ->update(['id' => (string) Str::uuid(), 'created_at' => $row->created_at ?? now(), 'updated_at' => now()]));
    }
}
