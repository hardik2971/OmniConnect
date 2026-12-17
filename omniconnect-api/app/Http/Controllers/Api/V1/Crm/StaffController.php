<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\Appointment;
use App\Models\BusinessUser;
use App\Models\StaffMember;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleCalendarService;
use App\Services\Crm\PipelineService;
use App\Services\Crm\SchedulingService;
use App\Services\Inbox\BusinessHoursService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /staff: the people customers can book. ?status=active|inactive */
class StaffController extends CrudController
{
    protected string $model = StaffMember::class;

    protected array $searchable = ['name', 'designation', 'email', 'phone'];

    protected string $defaultSort = 'name';

    protected array $with = ['user:id,name'];

    public function __construct(private SchedulingService $scheduling) {}

    protected function query(Request $request): Builder
    {
        $status = $request->query('status');

        return parent::query($request)
            ->when($status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false));
    }

    public function index(Request $request): JsonResponse
    {
        $request->query->set('order', $request->query('order', 'asc'));

        return parent::index($request);
    }

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'user_id' => ['nullable', 'uuid', Rule::unique('staff_members', 'user_id')->where('business_id', Tenant::idOrFail())->ignore($request->route('id'))],
            'designation' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'color' => [Rule::in(PipelineService::COLORS)],
            'is_active' => ['boolean'],
            'timezone' => ['nullable', 'string', 'max:64', fn ($a, $v, $fail) => Timezones::normalize((string) $v) ?: $fail('Choose a valid timezone.')],
            'working_hours' => ['array', 'max:7'],
            'working_hours.*.day' => ['required', Rule::in(BusinessHoursService::DAYS)],
            'working_hours.*.enabled' => ['required', 'boolean'],
            'working_hours.*.start' => ['required', 'date_format:H:i'],
            'working_hours.*.end' => ['required', 'date_format:H:i', 'different:working_hours.*.start'],
            // "primary", an e-mail address or a …@group.calendar.google.com id, reached through the workspace's Google connection.
            'google_calendar_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._%+\-@#]+$/'],
        ];
    }

    protected function updateRules(Request $request, Model $record): array
    {
        // Nested keys keep 'required': a sent day must be complete.
        return collect($this->storeRules($request))
            ->map(fn (array $rules, string $key) => str_contains($key, '.') ? $rules : ['sometimes', ...$rules])->all();
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (! empty($data['user_id']) && ! BusinessUser::where('business_id', Tenant::idOrFail())->where('user_id', $data['user_id'])
            ->where('is_active', true)->whereNotNull('accepted_at')->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Choose an active member of this workspace.']);
        }
        if (isset($data['timezone'])) {
            $data['timezone'] = Timezones::normalize($data['timezone']);
        }
        if (array_key_exists('google_calendar_id', $data)) {
            $data['google_calendar_id'] = trim((string) $data['google_calendar_id']) ?: null;
            if ($data['google_calendar_id'] !== $record->google_calendar_id) {
                $data += ['google_calendar_access' => null, 'google_calendar_checked_at' => null]; // the last check was of another calendar
            }
        }
        if (isset($data['working_hours']) || ! $record->exists) {
            $data['working_hours'] = $this->scheduling->normaliseHours($data['working_hours'] ?? null);
        }

        return $data;
    }

    protected function transform(Model $record): array
    {
        return $this->scheduling->formatStaff($record);
    }

    /** "Verify calendar access": can the workspace's Google account see and change this calendar? Body: calendar_id (default: the saved one). */
    public function verifyCalendar(Request $request, string $id, GoogleCalendarService $calendar): JsonResponse
    {
        $staff = StaffMember::findOrFail($id);
        $data = $request->validate(['calendar_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._%+\-@#]+$/']]);
        $calendarId = trim((string) ($data['calendar_id'] ?? '')) ?: $staff->google_calendar_id;
        if (! $calendarId) {
            throw ValidationException::withMessages(['calendar_id' => 'Enter the calendar ID first.']);
        }
        try {
            $result = $calendar->verify($calendarId);
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
        if ($calendarId === $staff->google_calendar_id) {
            $staff->update(['google_calendar_access' => $result['access_role'], 'google_calendar_checked_at' => now()]);
        }

        return ApiResponse::success($result, $result['writable'] ? 'Calendar access confirmed' : 'This calendar is not shared with edit rights');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $staff = StaffMember::findOrFail($id);
        $upcoming = Appointment::where('staff_member_id', $staff->id)->where('status', 'scheduled')->where('ends_at', '>', now())->count();
        if ($upcoming) {
            throw ValidationException::withMessages(['staff' => "{$staff->name} has {$upcoming} upcoming ".($upcoming === 1 ? 'appointment' : 'appointments').'. Move or cancel '.($upcoming === 1 ? 'it' : 'them').' first.']);
        }
        $staff->delete();

        return ApiResponse::success(null, 'Deleted');
    }
}
