<?php

namespace App\Http\Controllers\Api\V1\Groups;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessagePin;
use App\Models\GroupParticipant;
use App\Models\MessageTemplate;
use App\Services\Groups\GroupService;
use App\Services\Inbox\TemplateParams;
use App\Services\Inbox\UploadService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** /groups — WhatsApp groups owned by the business number. */
class GroupController extends Controller
{
    public function __construct(private GroupService $groups) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:active,suspended,deleted', 'per_page' => 'nullable|integer|min:1|max:100']);
        $q = Group::query()->where('status', $request->query('status', 'active'));
        if ($search = trim((string) $request->query('search'))) {
            $q->where('subject', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($q->orderByDesc('last_message_at')->orderByDesc('created_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (Group $g) => $this->groups->format($g));
    }

    public function sync(): JsonResponse
    {
        $n = $this->groups->sync($this->business());

        return ApiResponse::success(['synced' => $n], "Synced {$n} groups");
    }

    public function show(string $id): JsonResponse
    {
        $g = Group::findOrFail($id);
        $participants = GroupParticipant::where('group_id', $g->id)->whereIn('status', ['joined', 'pending'])->orderBy('created_at')->get()
            ->map(fn ($p) => ['wa_id' => $p->wa_id, 'name' => $p->display_name, 'contact_id' => $p->contact_id, 'is_admin' => (bool) $p->is_admin, 'status' => $p->status])->all();

        return ApiResponse::success($this->groups->format($g) + ['participants' => $participants]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required_without:subject|nullable|string|max:128',
            'subject' => 'nullable|string|max:128',
            'description' => 'nullable|string|max:2048',
            'participants' => 'nullable|array|max:'.GroupService::MAX_GROUP_CUSTOMERS,
            'participants.*' => 'string|max:32',
        ]);
        $g = $this->groups->create($this->business(), $data['name'] ?? $data['subject'], $data['description'] ?? null, $data['participants'] ?? [], $request->user());

        return ApiResponse::created($this->groups->format($g), 'Group creation requested');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'sometimes|string|max:128', 'subject' => 'sometimes|string|max:128', 'description' => 'sometimes|nullable|string|max:2048']);
        $g = $this->groups->update($this->business(), Group::findOrFail($id), $data);

        return ApiResponse::success($this->groups->format($g), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        $this->groups->delete($this->business(), Group::findOrFail($id));

        return ApiResponse::success(null, 'Group deleted');
    }

    public function messages(Request $request, string $id): JsonResponse
    {
        $request->validate(['per_page' => 'nullable|integer|min:1|max:100']);
        $g = Group::findOrFail($id);
        $page = GroupMessage::with('pin')->where('group_id', $g->id)->orderByDesc('created_at')->paginate(min(max((int) $request->query('per_page', 50), 1), 100));

        return response()->json([
            'success' => true, 'message' => 'OK',
            'data' => array_map(fn ($m) => $this->groups->formatMessage($m), array_reverse($page->items())),
            'pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'total_pages' => $page->lastPage()],
        ]);
    }

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['text' => 'required|string|max:4096']);
        $m = $this->groups->sendText($this->business(), Group::findOrFail($id), $data['text'], $request->user());

        return $this->sent($m);
    }

    public function sendMedia(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['file' => 'required|file|max:102400', 'caption' => 'nullable|string|max:1024']);
        $upload = app(UploadService::class)->store($request->file('file'), null, $request->user()->id, 'groups');
        $m = $this->groups->sendMedia($this->business(), Group::findOrFail($id), $upload, $data['caption'] ?? null, $request->user());

        return $this->sent($m);
    }

    public function sendTemplate(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:512', 'language' => 'nullable|string|max:10', 'variables' => 'nullable|array']);
        $t = MessageTemplate::where('name', $data['name'])->when(! empty($data['language']), fn ($q) => $q->where('language', $data['language']))->firstOrFail();
        $components = app(TemplateParams::class)->build($t, $data['variables'] ?? []);
        $m = $this->groups->sendTemplate($this->business(), Group::findOrFail($id), $t, $components, $data['variables'] ?? [], $request->user());

        return $this->sent($m);
    }

    public function pins(string $id): JsonResponse
    {
        $g = Group::findOrFail($id);
        $ids = GroupMessagePin::where('group_id', $g->id)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->pluck('group_message_id');
        $rows = GroupMessage::with('pin')->whereIn('id', $ids)->orderByDesc('created_at')->get();

        return ApiResponse::success($rows->map(fn ($m) => $this->groups->formatMessage($m))->values());
    }

    public function media(string $id, string $messageId): Response
    {
        $m = GroupMessage::where('group_id', $id)->findOrFail($messageId);
        $file = $this->groups->downloadMedia($this->business(), $m);

        return response($file['contents'], 200, ['Content-Type' => $file['mime_type'], 'Cache-Control' => 'private, max-age=86400']);
    }

    public function pin(Request $request, string $id, string $messageId): JsonResponse
    {
        $data = $request->validate(['duration' => ['nullable', Rule::in(array_keys(GroupService::PIN_DURATIONS))]]);
        $g = Group::findOrFail($id);
        $m = GroupMessage::where('group_id', $g->id)->findOrFail($messageId);
        $this->groups->pin($this->business(), $g, $m, $data['duration'] ?? '7d', $request->user());

        return ApiResponse::success($this->groups->formatMessage($m->fresh('pin')), 'Message pinned');
    }

    public function unpin(string $id, string $messageId): JsonResponse
    {
        $g = Group::findOrFail($id);
        $m = GroupMessage::where('group_id', $g->id)->findOrFail($messageId);
        $this->groups->unpin($this->business(), $g, $m);

        return ApiResponse::success($this->groups->formatMessage($m->fresh('pin')), 'Message unpinned');
    }

    public function read(string $id, string $messageId): JsonResponse
    {
        $m = GroupMessage::where('group_id', $id)->findOrFail($messageId);
        $this->groups->markRead($this->business(), $m);

        return ApiResponse::success(['read' => true], 'Marked as read');
    }

    public function removeParticipants(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['participants' => 'required|array|min:1|max:100', 'participants.*' => 'string|max:32']);
        $n = $this->groups->removeParticipants($this->business(), Group::findOrFail($id), $data['participants']);

        return ApiResponse::success(['removed' => $n], 'Participants removed');
    }

    public function inviteLink(string $id): JsonResponse
    {
        $link = $this->groups->inviteLink($this->business(), Group::findOrFail($id));

        return ApiResponse::success(['link' => $link, 'invite_link' => $link]);
    }

    public function resetInviteLink(string $id): JsonResponse
    {
        $link = $this->groups->inviteLink($this->business(), Group::findOrFail($id), true);

        return ApiResponse::success(['link' => $link, 'invite_link' => $link], 'Invite link reset');
    }

    public function joinRequests(string $id): JsonResponse
    {
        return ApiResponse::success($this->groups->joinRequests($this->business(), Group::findOrFail($id)));
    }

    public function approveJoinRequests(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, true);
    }

    public function rejectJoinRequests(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, false);
    }

    private function decide(Request $request, string $id, bool $approve): JsonResponse
    {
        $data = $request->validate(['participants' => 'required|array|min:1|max:100', 'participants.*' => 'string|max:64']);
        $n = $this->groups->decideJoinRequests($this->business(), Group::findOrFail($id), $data['participants'], $approve, $request->user());

        return ApiResponse::success(['count' => $n], $approve ? 'Join requests approved' : 'Join requests rejected');
    }

    private function sent(GroupMessage $m): JsonResponse
    {
        return ApiResponse::success($this->groups->formatMessage($m), $m->status === 'failed' ? ($m->error_message ?: 'WhatsApp rejected the message.') : 'Message sent', 201);
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }
}
