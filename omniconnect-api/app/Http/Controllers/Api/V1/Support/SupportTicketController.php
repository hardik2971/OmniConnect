<?php

namespace App\Http\Controllers\Api\V1\Support;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Services\Support\SupportTicketService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /support-tickets: members see their own tickets; owners and administrators see the workspace's. */
class SupportTicketController extends Controller
{
    private const ATTACHMENT = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'];

    public function __construct(private SupportTicketService $tickets) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(SupportTicket::STATUSES)],
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $counts = $this->visible($request)->toBase()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
        $q = $this->visible($request)->with('user:id,name')->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s));
        if (($search = trim((string) ($f['search'] ?? ''))) !== '') {
            $number = ltrim($search, '#');
            $q->where(fn ($w) => $w->where('subject', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->when(ctype_digit($number), fn ($w) => $w->orWhere('number', (int) $number)));
        }
        $response = ApiResponse::paginated($q->orderByDesc('last_reply_at')->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn (SupportTicket $t) => $this->tickets->format($t));

        return $response->setData($response->getData(true) + ['counts' => ['all' => (int) $counts->sum()]
            + collect(SupportTicket::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->tickets->format($this->visible($request)->with(['user:id,name', 'messages'])->findOrFail($id), true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => 'required|string|max:255',
            'category' => ['nullable', Rule::in(SupportTicket::CATEGORIES)],
            'priority' => ['nullable', Rule::in(SupportTicket::PRIORITIES)],
            'body' => 'required|string|max:10000',
            'attachment' => self::ATTACHMENT,
        ]);
        $ticket = $this->tickets->open($request->user(), $data, $request->file('attachment'));

        return ApiResponse::created($this->tickets->format($ticket->load(['user:id,name', 'messages']), true));
    }

    public function reply(Request $request, string $id): JsonResponse
    {
        $ticket = $this->visible($request)->findOrFail($id);
        $data = $request->validate(['body' => 'required|string|max:10000', 'attachment' => self::ATTACHMENT]);
        $this->tickets->reply($ticket, $request->user(), $data['body'], $request->file('attachment'));

        return ApiResponse::created($this->tickets->format($ticket->fresh(['user:id,name', 'messages']), true));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $ticket = $this->visible($request)->with(['user:id,name', 'messages'])->findOrFail($id);
        $this->tickets->close($ticket);

        return ApiResponse::success($this->tickets->format($ticket, true), 'Ticket closed');
    }

    public function attachment(Request $request, string $id, string $messageId): StreamedResponse|JsonResponse
    {
        $ticket = $this->visible($request)->findOrFail($id);
        $message = SupportTicketMessage::where('support_ticket_id', $ticket->id)->whereNotNull('attachment_path')->findOrFail($messageId);
        $disk = Storage::disk(SupportTicketService::DISK);
        if (! $disk->exists($message->attachment_path)) {
            return ApiResponse::error('The file is no longer available.', 404);
        }

        return $disk->download($message->attachment_path, $message->attachment_name, ['X-Content-Type-Options' => 'nosniff']);
    }

    /** The OmniConnect team answers here with the x-support-desk-secret header; a workspace role can't. */
    public function answer(Request $request, string $id): JsonResponse
    {
        $secret = (string) config('services.support.desk_secret');
        if ($secret === '') {
            return ApiResponse::error('Not found.', 404);
        }
        if (! hash_equals(hash('sha256', $secret), hash('sha256', (string) $request->header('x-support-desk-secret')))) {
            return ApiResponse::error('Invalid secret.', 401);
        }
        $data = $request->validate(['body' => 'required|string|max:10000', 'agent_name' => 'nullable|string|max:100', 'resolve' => 'nullable|boolean']);
        $ticket = SupportTicket::withoutGlobalScope('business')->findOrFail($id);
        $this->tickets->answer($ticket, $data['agent_name'] ?? 'OmniConnect support', $data['body'], (bool) ($data['resolve'] ?? false));

        return ApiResponse::success(null, 'Answer sent');
    }

    private function visible(Request $request): Builder
    {
        $all = (bool) array_intersect($request->user()->roles(), Role::superRoles());

        return SupportTicket::query()->when(! $all, fn ($q) => $q->where('user_id', $request->user()->id));
    }
}
