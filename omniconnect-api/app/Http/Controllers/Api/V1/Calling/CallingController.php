<?php

namespace App\Http\Controllers\Api\V1\Calling;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Call;
use App\Models\Contact;
use App\Services\Calling\CallService;
use App\Services\Contacts\ContactService;
use App\Support\ApiResponse;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        if (! empty($data['from'])) {
            $q->where('created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $q->where('created_at', '<=', $data['to']);
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate((int) ($data['per_page'] ?? 20)), 'OK', fn (Call $c) => $this->calls->format($c));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->calls->format(Call::findOrFail($id)));
    }

    public function initiate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => 'required_without:phone|nullable|uuid',
            'phone' => 'required_without:contact_id|nullable|string|max:32',
            'sdp' => 'nullable|string|max:20000',
        ]);
        $contact = ! empty($data['contact_id']) ? Contact::findOrFail($data['contact_id']) : $this->contactForPhone($data['phone']);
        $result = $this->calls->initiate($this->business(), $contact, $data['sdp'] ?? null, $request->user());

        return ApiResponse::success($result, $result['message'] ?? 'Calling');
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['sdp' => 'required|string|max:20000']);
        $call = $this->calls->answer($this->business(), Call::findOrFail($id), $data['sdp'], $request->user());

        return ApiResponse::success($this->calls->format($call), 'Call answered');
    }

    public function end(Request $request, string $id): JsonResponse
    {
        $call = $this->calls->end($this->business(), Call::findOrFail($id), $request->user());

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

    private function contactForPhone(string $phone): Contact
    {
        $parsed = Phone::parse($phone);
        if (! $parsed['valid']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['phone' => 'Enter a valid phone number with country code.']);
        }

        return app(ContactService::class)->findOrCreateInbound(Tenant::idOrFail(), $parsed['wa_id'], null)[0];
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }
}
