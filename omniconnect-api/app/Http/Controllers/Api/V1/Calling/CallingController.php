<?php

namespace App\Http\Controllers\Api\V1\Calling;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Calling\CallService;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Support\ApiResponse;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** /calling — WhatsApp Business Calling. */
class CallingController extends Controller
{
    public function __construct(private CallService $calls) {}

    public function settings(): JsonResponse
    {
        return ApiResponse::success($this->calls->settings($this->business()));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'calling_enabled' => 'sometimes|boolean',
            'calling_language' => 'sometimes|nullable|string|max:10',
            'call_auto_assign_user_id' => 'sometimes|nullable|uuid',
            'call_icon_visibility' => 'sometimes|in:DEFAULT,DISABLE_ALL',
            'callback_permission_status' => 'sometimes|in:ENABLED,DISABLED',
            'call_transcripts_enabled' => 'sometimes|boolean',
        ]);

        return ApiResponse::success($this->calls->updateSettings($this->business(), $data), 'Calling settings saved');
    }

    public function permissions(Request $request): JsonResponse
    {
        return ApiResponse::success($this->calls->permissions($request->user()));
    }

    public function readiness(): JsonResponse
    {
        return ApiResponse::success($this->calls->readiness($this->business()));
    }

    public function index(Request $request): JsonResponse
    {
        [$q, $data] = $this->filtered($request);

        return ApiResponse::paginated($q->paginate((int) ($data['per_page'] ?? 20)), 'OK', fn (Call $c) => $this->calls->format($c));
    }

    /** GET /calling/calls/export — the list as CSV, with the same filters. */
    public function export(Request $request): Response
    {
        [$q] = $this->filtered($request);
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());
        $rows = $q->limit(10000)->get()->map(function (Call $c) use ($mask) {
            $row = $this->calls->format($c);
            $phone = $row['contact']['phone'] ?? null;

            return ['name' => $row['contact']['name'] ?? null, 'phone' => $mask ? Phone::mask($phone) : $phone, 'agent' => $row['agent']['name'] ?? null] + $row;
        });
        $headers = array_map(fn ($k, $v) => ['key' => $k, 'label' => $v],
            ['name', 'phone', 'direction', 'status', 'agent', 'duration_seconds', 'created_at', 'answered_at', 'ended_at', 'end_reason', 'meta_call_id'],
            ['Contact', 'Phone', 'Direction', 'Status', 'Agent', 'Duration (seconds)', 'Started', 'Answered', 'Ended', 'End reason', 'Call ID']);

        return response(AnalyticsSupport::toCsv($headers, $rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="calls.csv"',
        ]);
    }

    /** @return array{0: Builder, 1: array} */
    private function filtered(Request $request): array
    {
        $data = $request->validate([
            'direction' => 'nullable|in:inbound,outbound,incoming,outgoing',
            'status' => 'nullable|string|max:128',
            'contact_id' => 'nullable|uuid',
            'conversation_id' => 'nullable|uuid',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string|max:100',
        ]);
        $q = Call::query()->with(['contact:id,name,wa_id', 'user:id,name']);
        $user = $request->user();
        if (app(ChannelAccess::class)->restriction($user) !== null) {
            // Teammates limited to some channels: only calls of chats they may open; another chat reads as not found, like the inbox.
            if (! empty($data['conversation_id'])) {
                Conversation::withTrashed()->accessibleBy($user)->findOrFail($data['conversation_id']);
            }
            $q->whereIn('conversation_id', Conversation::withTrashed()->accessibleBy($user)->select('id'));
        }
        if (! empty($data['search'])) {
            // The list's search box: contact name or number.
            $term = '%'.addcslashes(trim($data['search']), '%_\\').'%';
            $digits = preg_replace('/\D+/', '', $data['search']);
            $q->whereHas('contact', fn ($c) => $c->where(fn ($w) => $w->where('name', 'like', $term)
                ->when($digits !== '', fn ($w) => $w->orWhere('wa_id', 'like', '%'.$digits.'%'))));
        }
        if (! empty($data['direction'])) {
            $q->where('direction', in_array($data['direction'], ['inbound', 'incoming'], true) ? 'incoming' : 'outgoing');
        }
        if (! empty($data['status'])) {
            $q->whereIn('status', array_values(array_filter(array_map('trim', explode(',', $data['status'])))));
        }
        foreach (['contact_id', 'conversation_id'] as $f) {
            if (! empty($data[$f])) {
                $q->where($f, $data[$f]);
            }
        }
        // A plain date means that whole day in the workspace timezone.
        $tz = AnalyticsSupport::businessZone(Tenant::idOrFail());
        $at = fn (string $value, bool $end) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ? ($end ? Carbon::parse($value, $tz)->endOfDay() : Carbon::parse($value, $tz)->startOfDay())->utc()
            : Carbon::parse($value)->utc();
        if (! empty($data['from'])) {
            $q->where('created_at', '>=', $at($data['from'], false));
        }
        if (! empty($data['to'])) {
            $q->where('created_at', '<=', $at($data['to'], true));
        }

        return [$q->orderByDesc('created_at'), $data];
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $call = $this->accessibleCall($request, $id);

        return ApiResponse::success($this->calls->format($call) + ['transcript' => $call->transcript, 'transcript_error' => $call->transcript_error]);
    }

    /** POST /calling/calls/{id}/recording — the sound of each side, to be written out and then deleted. */
    public function recording(Request $request, string $id): JsonResponse
    {
        $sound = ['nullable', 'file', 'max:24000', 'mimetypes:audio/webm,video/webm,audio/ogg,video/ogg,application/ogg,audio/mp4,video/mp4,audio/wav,audio/x-wav'];
        $request->validate(['agent' => ['required_without:customer', ...$sound], 'customer' => $sound]);
        $this->calls->transcribe($this->business(), $this->accessibleCall($request, $id), $request->user(), array_filter(['agent' => $request->file('agent'), 'customer' => $request->file('customer')]));

        return ApiResponse::success(null, 'The call is being written out');
    }

    public function initiate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => 'required_without:phone|nullable|uuid',
            'phone' => 'required_without:contact_id|nullable|string|max:32',
            'sdp' => 'nullable|string|max:20000',
        ]);
        // Calls happen in the workspace WhatsApp chat: not for teammates limited to other channels.
        app(ChannelAccess::class)->ensure($request->user(), new Conversation(['business_id' => Tenant::idOrFail(), 'channel' => Conversation::WHATSAPP]));
        $contact = ! empty($data['contact_id']) ? Contact::findOrFail($data['contact_id']) : $this->contactForPhone($data['phone']);
        $result = $this->calls->initiate($this->business(), $contact, $data['sdp'] ?? null, $request->user());

        return ApiResponse::success($result, $result['message'] ?? 'Calling');
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['sdp' => 'required|string|max:20000']);
        $call = $this->calls->answer($this->business(), $this->accessibleCall($request, $id), $data['sdp'], $request->user());

        return ApiResponse::success($this->calls->format($call), 'Call answered');
    }

    public function end(Request $request, string $id): JsonResponse
    {
        $call = $this->calls->end($this->business(), $this->accessibleCall($request, $id), $request->user());

        return ApiResponse::success($this->calls->format($call->fresh()), 'Call ended');
    }

    /** Local/testing only: fakes an incoming call so the ringing UI can be exercised without Meta. */
    public function simulateIncoming(Request $request): JsonResponse
    {
        if (! app()->environment(['local', 'testing'])) {
            return ApiResponse::error('Call simulation is only available in local development.', 403);
        }
        $data = $request->validate(['contact_id' => 'required_without:phone|nullable|uuid', 'phone' => 'required_without:contact_id|nullable|string|max:32']);
        $contact = ! empty($data['contact_id']) ? Contact::findOrFail($data['contact_id']) : $this->contactForPhone($data['phone']);
        $call = $this->calls->simulateIncoming($this->business(), $contact);

        return ApiResponse::created($this->calls->format($call), 'Simulated incoming call');
    }

    /** A call of a chat this member may open; another reads as not found, like the inbox. */
    private function accessibleCall(Request $request, string $id): Call
    {
        $call = Call::findOrFail($id);
        if (app(ChannelAccess::class)->restriction($request->user()) !== null) {
            Conversation::withTrashed()->accessibleBy($request->user())->findOrFail($call->conversation_id);
        }

        return $call;
    }

    private function contactForPhone(string $phone): Contact
    {
        $parsed = Phone::parse($phone);
        if (! $parsed['valid']) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid phone number with country code.']);
        }

        return app(ContactService::class)->findOrCreateInbound(Tenant::idOrFail(), $parsed['wa_id'], null)[0];
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }
}
