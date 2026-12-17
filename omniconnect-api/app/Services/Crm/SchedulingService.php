<?php

namespace App\Services\Crm;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\SchedulingLink;
use App\Models\StaffMember;
use App\Models\User;
use App\Services\Connectors\GoogleCalendarService;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\BusinessHoursService;
use App\Services\Notifications\NotificationService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Phone;
use App\Support\Tenant;
use App\Support\Timezones;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Staff availability and appointments. Working hours are wall-clock times in the staff member's
 * timezone; appointments are stored in UTC. A booking locks the staff row before checking for
 * overlaps, so two people can't take the same slot.
 */
class SchedulingService
{
    /** Length of an appointment booked by hand without a service. */
    public const MANUAL_MINUTES = 30;

    public function __construct(private BusinessHoursService $hours, private GoogleCalendarService $calendar) {}

    public function businessTimezone(): string
    {
        return Timezones::normalize((string) Business::find(Tenant::idOrFail())?->timezone) ?? 'UTC';
    }

    public function staffTimezone(StaffMember $staff): string
    {
        return $staff->timezone ?: $this->businessTimezone();
    }

    /** @return array<int, array{day: string, enabled: bool, start: string, end: string}> */
    public function normaliseHours(?array $days): array
    {
        return $this->hours->normalise(['days' => $days ?? []], 'UTC')['days'];
    }

    public function newSlug(string $name): string
    {
        return ltrim(rtrim(mb_substr(Str::slug($name), 0, 60), '-').'-'.Str::lower(Str::random(8)), '-');
    }

    // ── Availability ─────────────────────────────────────────────────────────

    /**
     * Bookable start times of a link for the given dates (inclusive, in $timezone).
     *
     * @return array<string, string[]> date (Y-m-d) → ISO start times
     */
    public function slots(SchedulingLink $link, string $from, string $to, string $timezone): array
    {
        $start = Carbon::parse($from, $timezone)->startOfDay()->max(now()->addMinutes($link->min_notice_minutes));
        $end = Carbon::parse($to, $timezone)->endOfDay()->min(now()->addDays($link->max_days_ahead));

        $out = [];
        foreach ($this->activeStaff($link) as $staff) {
            foreach ($this->staffSlots($staff, $link, $start, $end) as $slot) {
                $out[$slot->getTimestamp()] = $slot;
            }
        }
        ksort($out);

        return collect($out)->groupBy(fn (Carbon $s) => $s->copy()->timezone($timezone)->format('Y-m-d'))
            ->map(fn (Collection $g) => $g->map(fn (Carbon $s) => $s->copy()->utc()->toIso8601ZuluString())->values()->all())->all();
    }

    /** @return Carbon[] free start times from $from to $to */
    private function staffSlots(StaffMember $staff, SchedulingLink $link, Carbon $from, Carbon $to): array
    {
        if ($from->gte($to)) {
            return [];
        }
        $busy = Appointment::where('staff_member_id', $staff->id)->where('status', 'scheduled')
            ->where('busy_until', '>', $from->copy()->utc())
            ->where('starts_at', '<', $to->copy()->utc()->addMinutes($link->duration_minutes + $link->buffer_minutes))
            ->get();
        $elsewhere = $this->calendar->busy($staff, $from, $to->copy()->addMinutes($link->duration_minutes + $link->buffer_minutes));

        $slots = [];
        foreach ($this->workingPeriods($staff, $from, $to) as [$open, $close]) {
            for ($slot = $open->copy(); $slot->copy()->addMinutes($link->duration_minutes)->lte($close); $slot->addMinutes($link->duration_minutes)) {
                if ($slot->lt($from) || $slot->gt($to)) {
                    continue;
                }
                $busyUntil = $slot->copy()->addMinutes($link->duration_minutes + $link->buffer_minutes);
                if (! $busy->contains(fn (Appointment $a) => $a->starts_at->lt($busyUntil) && $a->busy_until->gt($slot))
                    && ! collect($elsewhere)->contains(fn (array $b) => $b[0]->lt($busyUntil) && $b[1]->gt($slot))) {
                    $slots[] = $slot->copy();
                }
            }
        }

        return $slots;
    }

    /** @return array<int, array{0: Carbon, 1: Carbon}> shifts touching the period; a shift may end after midnight */
    private function workingPeriods(StaffMember $staff, Carbon $from, Carbon $to): array
    {
        $tz = $this->staffTimezone($staff);
        $days = collect($staff->working_hours)->keyBy('day');
        $periods = [];
        $last = $to->copy()->timezone($tz)->startOfDay();
        for ($date = $from->copy()->timezone($tz)->startOfDay()->subDay(); $date->lte($last); $date->addDay()) {
            $day = $days[strtolower($date->englishDayOfWeek)] ?? null;
            if (! $day || ! $day['enabled']) {
                continue;
            }
            $open = $date->copy()->setTimeFromTimeString($day['start']);
            $close = $date->copy()->setTimeFromTimeString($day['end']);
            if ($close->lte($open)) {
                $close = $date->copy()->addDay()->setTimeFromTimeString($day['end']);
            }
            $periods[] = [$open, $close];
        }

        return $periods;
    }

    private function activeStaff(SchedulingLink $link): Collection
    {
        return $link->staff()->where('is_active', true)->orderBy('name')->get();
    }

    // ── Booking ──────────────────────────────────────────────────────────────

    /** Books from the app; may be outside working hours. $data: contact_id, starts_at, staff_member_id?, scheduling_link_id?, notes? */
    public function bookManual(array $data, User $actor): Appointment
    {
        $link = ! empty($data['scheduling_link_id']) ? SchedulingLink::findOrFail($data['scheduling_link_id']) : null;
        $starts = Carbon::parse($data['starts_at'])->utc();
        [$ends, $busyUntil] = $this->period($starts, $link);

        return DB::transaction(function () use ($data, $link, $starts, $ends, $busyUntil, $actor) {
            $staff = $this->chooseStaff($data['staff_member_id'] ?? null, $link, $starts, $busyUntil, $actor);

            return $this->store([
                'contact_id' => $data['contact_id'], 'staff_member_id' => $staff?->id, 'scheduling_link_id' => $link?->id,
                'starts_at' => $starts, 'ends_at' => $ends, 'busy_until' => $busyUntil,
                'timezone' => $staff ? $this->staffTimezone($staff) : $this->businessTimezone(),
                'notes' => $data['notes'] ?? null, 'source' => 'manual', 'created_by' => $actor->id,
            ], $staff, $actor);
        });
    }

    /** Books from the public page. Only a time slots() would offer is accepted. */
    public function bookPublic(SchedulingLink $link, array $data): Appointment
    {
        $starts = Carbon::parse($data['starts_at'])->utc();
        $phone = Phone::parse($data['phone'], $data['country_code'] ?? null, null);
        if (! $phone['valid']) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid phone number with its country code.']);
        }

        // Asked before the rows are locked, and remembered: a slow answer must not hold up other bookings.
        $staff = $this->activeStaff($link);
        $staff->each(fn (StaffMember $s) => $this->staffSlots($s, $link, $starts, $starts->copy()->addSecond()));

        return DB::transaction(function () use ($link, $data, $starts, $phone, $staff) {
            $staffIds = $staff->pluck('id');
            $candidates = StaffMember::whereIn('id', $staffIds)->orderBy('id')->lockForUpdate()->get();
            $inRange = $starts->gte(now()->addMinutes($link->min_notice_minutes)) && $starts->lte(now()->addDays($link->max_days_ahead));
            $free = ! $inRange ? collect() : $candidates->filter(fn (StaffMember $s) => collect($this->staffSlots($s, $link, $starts, $starts->copy()->addSecond()))
                ->contains(fn (Carbon $slot) => $slot->eq($starts)));
            if ($free->isEmpty()) {
                throw ValidationException::withMessages(['starts_at' => 'That time is no longer available. Please choose another one.']);
            }
            $staff = $this->leastBooked($free, $starts);

            // The visitor isn't verified, so a contact that already has this number is never changed.
            $contact = Contact::where('wa_id', $phone['wa_id'])->first();
            if (! $contact) {
                if (! app(EntitlementService::class)->checkLimit(Tenant::idOrFail(), 'contacts_max', 1)['allowed']) {
                    throw ValidationException::withMessages(['phone' => 'Online booking isn\'t available right now. Please contact the business directly.']);
                }
                $contact = app(ContactService::class)->create([
                    'name' => $data['name'], 'country_code' => $phone['country_code'], 'contact_no' => $phone['phone'],
                    'email' => $data['email'] ?? null, 'source' => 'Booking page',
                ], null);
            }
            [$ends, $busyUntil] = $this->period($starts, $link);

            return $this->store([
                'contact_id' => $contact->id, 'staff_member_id' => $staff->id, 'scheduling_link_id' => $link->id,
                'starts_at' => $starts, 'ends_at' => $ends, 'busy_until' => $busyUntil, 'timezone' => $this->staffTimezone($staff),
                'notes' => $data['notes'] ?? null, 'source' => 'link',
            ], $staff, null);
        });
    }

    /** Changes time, staff, notes or status. Only a scheduled appointment can be moved. */
    public function update(Appointment $a, array $data): Appointment
    {
        return DB::transaction(function () use ($a, $data) {
            $status = $data['status'] ?? $a->status;
            $moves = isset($data['starts_at']) || array_key_exists('staff_member_id', $data);
            if ($moves && $status !== 'scheduled') {
                throw ValidationException::withMessages(['status' => 'Only a scheduled appointment can be moved.']);
            }
            if (array_key_exists('notes', $data)) {
                $a->notes = $data['notes'];
            }
            if (isset($data['starts_at'])) {
                $starts = Carbon::parse($data['starts_at'])->utc();
                $length = (int) $a->starts_at->diffInMinutes($a->ends_at);
                $blocked = (int) $a->starts_at->diffInMinutes($a->busy_until);
                $a->fill(['starts_at' => $starts, 'ends_at' => $starts->copy()->addMinutes($length), 'busy_until' => $starts->copy()->addMinutes($blocked)]);
            }
            if (array_key_exists('staff_member_id', $data)) {
                $a->staff_member_id = $data['staff_member_id'];
            }
            $reopened = $status === 'scheduled' && $a->status !== 'scheduled';
            if ($a->staff_member_id && ($moves || $reopened)) {
                $this->lockFree($a->staff_member_id, $a->starts_at, $a->busy_until, $a->id);
            }
            $a->status = $status;
            $a->save();

            return $a->fresh(['contact', 'staff', 'link']);
        });
    }

    /** @return array{0: Carbon, 1: Carbon} [ends_at, busy_until] */
    private function period(Carbon $starts, ?SchedulingLink $link): array
    {
        $minutes = $link?->duration_minutes ?? self::MANUAL_MINUTES;

        return [$starts->copy()->addMinutes($minutes), $starts->copy()->addMinutes($minutes + ($link?->buffer_minutes ?? 0))];
    }

    private function lockFree(string $staffId, Carbon $starts, Carbon $busyUntil, ?string $ignoreId = null): StaffMember
    {
        $staff = StaffMember::whereKey($staffId)->lockForUpdate()->firstOrFail();
        if (! $staff->is_active) {
            throw ValidationException::withMessages(['staff_member_id' => "{$staff->name} isn't taking appointments."]);
        }
        if (! $this->isFree($staffId, $starts, $busyUntil, $ignoreId)) {
            throw ValidationException::withMessages(['starts_at' => "{$staff->name} already has an appointment at that time."]);
        }

        return $staff;
    }

    private function isFree(string $staffId, Carbon $starts, Carbon $busyUntil, ?string $ignoreId = null): bool
    {
        return ! Appointment::where('staff_member_id', $staffId)->where('status', 'scheduled')
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('starts_at', '<', $busyUntil)->where('busy_until', '>', $starts)->exists();
    }

    /** The chosen person; else the actor's own staff profile; else whoever is free with the fewest bookings that day. */
    private function chooseStaff(?string $staffId, ?SchedulingLink $link, Carbon $starts, Carbon $busyUntil, User $actor): ?StaffMember
    {
        if ($staffId) {
            return $this->lockFree($staffId, $starts, $busyUntil);
        }
        $pool = $link ? $this->activeStaff($link) : StaffMember::where('is_active', true)->get();
        if ($pool->isEmpty()) {
            return null; // no staff directory yet: the appointment stays unassigned
        }
        $free = StaffMember::whereIn('id', $pool->pluck('id'))->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (StaffMember $s) => $this->isFree($s->id, $starts, $busyUntil));
        if ($free->isEmpty()) {
            throw ValidationException::withMessages(['starts_at' => 'Nobody is free at that time.']);
        }

        return $free->firstWhere('user_id', $actor->id) ?? $this->leastBooked($free, $starts);
    }

    private function leastBooked(Collection $staff, Carbon $starts): StaffMember
    {
        $day = $starts->copy()->timezone($this->businessTimezone());
        $counts = Appointment::whereIn('staff_member_id', $staff->pluck('id'))->where('status', 'scheduled')
            ->whereBetween('starts_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->toBase()->selectRaw('staff_member_id, COUNT(*) as c')->groupBy('staff_member_id')->pluck('c', 'staff_member_id');

        return $staff->sortBy(fn (StaffMember $s) => [(int) ($counts[$s->id] ?? 0), $s->name])->first();
    }

    private function store(array $attributes, ?StaffMember $staff, ?User $actor): Appointment
    {
        $appointment = Appointment::create($attributes)->fresh(['contact', 'staff', 'link']);
        DB::afterCommit(fn () => $this->notifyBooked($appointment, $staff, $actor));

        return $appointment;
    }

    /** Tells the staff member; one without a sign-in has no bell, so owners and administrators are told instead. */
    private function notifyBooked(Appointment $a, ?StaffMember $staff, ?User $actor): void
    {
        $targets = $staff?->user_id
            ? [$staff->user_id]
            : BusinessUser::where('business_id', $a->business_id)->where('is_active', true)->whereNotNull('accepted_at')->get()
                ->filter(fn (BusinessUser $m) => array_intersect((array) $m->roles, Role::superRoles()))->pluck('user_id')->all();
        $targets = array_values(array_diff($targets, [$actor?->id]));
        if (! $targets) {
            return;
        }
        $local = $a->starts_at->copy()->timezone($a->timezone);
        app(NotificationService::class)->notify($a->business_id, $targets, 'appointment', 'New appointment',
            ($a->link?->name ?? 'Appointment').' with '.$a->contact?->name.' on '.$local->format('D j M, g:i A'),
            ['link' => '/calendar?date='.$local->format('Y-m-d'), 'appointment_id' => $a->id]);
    }

    // ── Formats ──────────────────────────────────────────────────────────────

    public function formatStaff(StaffMember $s): array
    {
        return $s->only(['id', 'user_id', 'name', 'designation', 'email', 'phone', 'color', 'is_active', 'timezone', 'working_hours', 'google_calendar_id', 'google_calendar_access']) + [
            'google_calendar_checked_at' => $s->google_calendar_checked_at?->toIso8601String(),
            'user_name' => $s->user?->name,
            'days_per_week' => collect($s->working_hours)->where('enabled', true)->count(),
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    public function formatLink(SchedulingLink $l): array
    {
        return $l->only(['id', 'name', 'slug', 'description', 'duration_minutes', 'buffer_minutes', 'min_notice_minutes', 'max_days_ahead', 'is_active']) + [
            'url' => rtrim((string) config('services.frontend_url'), '/').'/book?l='.$l->slug,
            'staff' => $l->staff->map(fn (StaffMember $s) => $s->only(['id', 'name', 'color', 'is_active']))->values()->all(),
            'appointments_count' => (int) ($l->appointments_count ?? 0),
            'created_at' => $l->created_at?->toIso8601String(),
        ];
    }

    public function formatAppointment(Appointment $a, bool $maskPhone = false): array
    {
        $phone = $a->contact?->plusNumber();

        return [
            'id' => $a->id,
            'contact_id' => $a->contact_id,
            'contact_name' => $a->contact?->name,
            'contact_phone' => $phone && $maskPhone ? Phone::mask($phone) : $phone,
            'staff_member_id' => $a->staff_member_id,
            'staff_name' => $a->staff?->name,
            'staff_color' => $a->staff?->color,
            'scheduling_link_id' => $a->scheduling_link_id,
            'service_name' => $a->link?->name,
            'starts_at' => $a->starts_at->toIso8601ZuluString(),
            'ends_at' => $a->ends_at->toIso8601ZuluString(),
            'timezone' => $a->timezone,
            'status' => $a->status,
            'source' => $a->source,
            'notes' => $a->notes,
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
