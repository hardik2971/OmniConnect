<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Services\Crm\SchedulingService;
use App\Services\Inbox\ConversationService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/** /appointments */
class AppointmentController extends Controller
{
    public function __construct(private SchedulingService $scheduling) {}

    /** ?from and ?to are dates in the workspace timezone (inclusive). */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'status' => ['nullable', Rule::in(Appointment::STATUSES)],
            'staff_member_id' => 'nullable|uuid',
            'contact_id' => 'nullable|uuid',
            'search' => 'nullable|string|max:100',
            'order' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:500',
        ]);
        $tz = $this->scheduling->businessTimezone();
        $q = Appointment::with(['contact', 'staff', 'link'])
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('starts_at', '>=', Carbon::parse($d, $tz)->startOfDay()->utc()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('starts_at', '<=', Carbon::parse($d, $tz)->endOfDay()->utc()));
        foreach (['status', 'staff_member_id', 'contact_id'] as $column) {
            $q->when($f[$column] ?? null, fn ($q, $v) => $q->where($column, $v));
        }
        $q->when(trim((string) ($f['search'] ?? '')), fn ($q, $s) => $q->whereHas('contact', fn ($c) => $c->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')));
        $mask = $this->mask($request);

        return ApiResponse::paginated($q->orderBy('starts_at', $f['order'] ?? 'desc')->paginate((int) ($f['per_page'] ?? 20)), 'OK',
            fn (Appointment $a) => $this->scheduling->formatAppointment($a, $mask));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required', 'uuid', $this->inBusiness('contacts')],
            'staff_member_id' => ['nullable', 'uuid', $this->inBusiness('staff_members')],
            'scheduling_link_id' => ['nullable', 'uuid', $this->inBusiness('scheduling_links')],
            'starts_at' => ['required', 'date', 'after:-5 minutes'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['starts_at.after' => 'Choose a time in the future.']);

        return ApiResponse::created($this->scheduling->formatAppointment($this->scheduling->bookManual($data, $request->user()), $this->mask($request)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $appointment = Appointment::findOrFail($id);
        $data = $request->validate([
            'starts_at' => ['sometimes', 'required', 'date', 'after:-5 minutes'],
            'staff_member_id' => ['sometimes', 'nullable', 'uuid', $this->inBusiness('staff_members')],
            'status' => ['sometimes', 'required', Rule::in(Appointment::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ], ['starts_at.after' => 'Choose a time in the future.']);

        return ApiResponse::success($this->scheduling->formatAppointment($this->scheduling->update($appointment, $data), $this->mask($request)), 'Updated');
    }

    private function inBusiness(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('business_id', Tenant::idOrFail());
    }

    private function mask(Request $request): bool
    {
        return app(ConversationService::class)->shouldMaskPhones($request->user());
    }
}
