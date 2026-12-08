<?php

namespace App\Http\Controllers\Api\V1\Notifications;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Services\Notifications\NotificationService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /notifications — the bell: the member's own notifications plus business-wide ones. */
class NotificationController extends Controller
{
    public function __construct(private NotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => 'nullable|in:all,read,unread',
            'unread' => 'nullable|in:true,false,1,0',
            'type' => 'nullable|string|max:32',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $q = $this->notifications->visibleTo($request->user()->id);
        $status = $data['status'] ?? (filter_var($data['unread'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'unread' : 'all');
        if ($status === 'unread') {
            $q->whereNull('read_at');
        } elseif ($status === 'read') {
            $q->whereNotNull('read_at');
        }
        if (! empty($data['type'])) {
            $q->where('type', $data['type']);
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate((int) ($data['per_page'] ?? 20)), 'OK',
            fn (Notification $n) => $this->notifications->format($n));
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return ApiResponse::success(['count' => $this->notifications->visibleTo($request->user()->id)->whereNull('read_at')->count()]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $n = $this->notifications->visibleTo($request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return ApiResponse::success(['updated' => $n], 'All notifications marked as read');
    }

    /** PATCH /read { ids[], is_read? } */
    public function read(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'uuid', 'is_read' => 'nullable|boolean']);
        $read = $data['is_read'] ?? true;
        $n = $this->notifications->visibleTo($request->user()->id)->whereIn('id', $data['ids'])->update(['read_at' => $read ? now() : null]);

        return ApiResponse::success(['updated' => $n], $read ? 'Marked as read' : 'Marked as unread');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['read' => 'required_without:is_read|boolean', 'is_read' => 'nullable|boolean']);
        $n = $this->notifications->visibleTo($request->user()->id)->findOrFail($id);
        $n->update(['read_at' => ($data['read'] ?? $data['is_read']) ? ($n->read_at ?? now()) : null]);

        return ApiResponse::success($this->notifications->format($n), 'Updated');
    }

    public function destroyAll(Request $request): JsonResponse
    {
        // Business-wide rows are shared, so only the member's own notifications are deleted; shared ones are marked read.
        $user = $request->user()->id;
        $deleted = Notification::where('user_id', $user)->delete();
        Notification::whereNull('user_id')->whereNull('read_at')->update(['read_at' => now()]);

        return ApiResponse::success(['deleted' => $deleted], 'Notifications cleared');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $n = $this->notifications->visibleTo($request->user()->id)->findOrFail($id);
        if ($n->user_id === null && ! $request->user()->hasAnyRole([])) {
            $n->update(['read_at' => $n->read_at ?? now()]);
        } else {
            $n->delete();
        }

        return ApiResponse::success(null, 'Deleted');
    }

    /** Dev helper: creates a sample notification for the caller. */
    public function simulate(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => 'nullable|string|max:32', 'title' => 'nullable|string|max:255', 'body' => 'nullable|string|max:512']);
        $created = $this->notifications->notify(Tenant::idOrFail(), [$request->user()->id], $data['type'] ?? 'system',
            $data['title'] ?? 'Test notification', $data['body'] ?? 'Notifications are working.', ['link' => '/notifications']);

        return ApiResponse::created($created ? $this->notifications->format($created[0]) : null,
            $created ? 'Notification created' : 'Notification suppressed by your preferences');
    }
}
