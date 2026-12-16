<?php

namespace App\Http\Controllers\Api\V1\Support;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Services\Support\SupportTicketService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /support-desk: where the OmniConnect team answers the tickets of every workspace (support.agent middleware).
 * Tickets are looked up without the tenant scope; everything below a ticket then runs inside its own workspace.
 */
class SupportDeskController extends Controller
{
    public function __construct(private SupportTicketService $tickets) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(SupportTicket::STATUSES)],
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $counts = $this->all()->toBase()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
        $q = $this->all()->with(['user:id,name,email', 'business:id,name,business_code'])->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s));
        if (($search = trim((string) ($f['search'] ?? ''))) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $q->where(fn ($w) => $w->where('subject', 'like', $like)
                ->orWhereHas('business', fn ($b) => $b->where('name', 'like', $like)->orWhere('business_code', 'like', $like))
                ->orWhereHas('user', fn ($u) => $u->where('email', 'like', $like)));
        }
        $response = ApiResponse::paginated($q->orderByDesc('last_reply_at')->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn (SupportTicket $t) => $this->tickets->formatForDesk($t));

        return $response->setData($response->getData(true) + ['counts' => ['all' => (int) $counts->sum()]
            + collect(SupportTicket::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all()]);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->detail($id));
    }

    public function reply(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['body' => 'required|string|max:10000', 'resolve' => 'nullable|boolean']);
        $this->tickets->answer($this->all()->findOrFail($id), $request->user()->name, $data['body'], (bool) ($data['resolve'] ?? false));

        return ApiResponse::created($this->detail($id), 'Answer sent');
    }

    public function attachment(string $id, string $messageId): StreamedResponse|JsonResponse
    {
        $ticket = $this->all()->findOrFail($id);

        return $this->tickets->download(SupportTicketMessage::withoutGlobalScope('business')
            ->where('support_ticket_id', $ticket->id)->whereNotNull('attachment_path')->findOrFail($messageId));
    }

    private function detail(string $id): array
    {
        $ticket = $this->all()->findOrFail($id);

        return Tenant::run($ticket->business_id, fn () => $this->tickets->formatForDesk(
            $ticket->load(['user:id,name,email', 'business:id,name,business_code', 'messages']), true));
    }

    private function all(): Builder
    {
        return SupportTicket::withoutGlobalScope('business');
    }
}
