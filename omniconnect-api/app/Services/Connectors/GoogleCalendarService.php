<?php

namespace App\Services\Connectors;

use App\Models\Appointment;
use App\Models\StaffMember;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Puts appointments into the connected Google Calendar, and keeps staff from being booked when they are busy there. A staff
 * member with their own calendar (shared with the connected Google account) gets their appointments and busy times there;
 * everyone else uses the account's main calendar as before.
 */
class GoogleCalendarService
{
    private const API = 'https://www.googleapis.com/calendar/v3';

    /** @var array<string, array> busy times already asked for in this request */
    private array $seen = [];

    public function __construct(private OAuthAccountService $accounts) {}

    /** The appointment's own id is the event id, so running twice never makes a second event. */
    public function push(Appointment $appointment): void
    {
        $account = $this->accounts->account(OAuthAccountService::GOOGLE_CALENDAR);
        if (! $account) {
            return;
        }
        $appointment->loadMissing(['contact', 'staff', 'link']);
        $id = str_replace('-', '', $appointment->id);
        $target = self::calendarOf($appointment->staff);
        $where = $appointment->google_calendar_id; // where the event is now; null: not added yet
        $events = fn (string $calendar) => self::API.'/calendars/'.rawurlencode($calendar).'/events';
        $gone = fn ($res) => in_array($res->status(), [204, 200, 404, 410], true);
        if ($appointment->status === 'cancelled') {
            if ($where === null) {
                return;
            }
            $res = $this->accounts->request($account, 'DELETE', $events($where).'/'.$id);
            $done = $gone($res);
        } else {
            if ($where !== null && $where !== $target) {
                // The staff member (or their calendar) changed: take the event out of the old calendar first.
                $this->accounts->request($account, 'DELETE', $events($where).'/'.$id);
            }
            $event = $this->event($appointment, $target === 'primary' ? ($account->settings['staff_member_id'] ?? null) : null);
            $res = $this->accounts->request($account, 'PUT', $events($target).'/'.$id, ['json' => $event]);
            if ($res->status() === 404) {
                $res = $this->accounts->request($account, 'POST', $events($target), ['json' => ['id' => $id] + $event]);
            }
            $done = $res->successful();
            if ($done && $where !== $target) {
                Appointment::query()->whereKey($appointment->id)->update(['google_calendar_id' => $target]); // no model events: no second push
            }
        }
        $error = $done ? null : 'Google Calendar: '.($res->json('error.message') ?? 'the request failed ('.$res->status().').');
        $account->update(['last_error' => $error] + ($done ? ['last_synced_at' => now()] : []));
        if ($error) {
            throw new ConnectorException($error, 422);
        }
    }

    /** The staff member's own calendar when set, else the connected account's main one. */
    public static function calendarOf(?StaffMember $staff): string
    {
        return $staff?->google_calendar_id ?: 'primary';
    }

    /** $ownerId: whose calendar "primary" is, when the event goes there; null when it goes to the staff member's own. */
    private function event(Appointment $a, ?string $ownerId): array
    {
        $at = fn ($t) => ['dateTime' => $t->copy()->utc()->toIso8601ZuluString(), 'timeZone' => $a->timezone ?: 'UTC'];

        return [
            'status' => 'confirmed', // brings back an event that was cancelled before
            'summary' => ($a->contact?->name ?: 'Customer').' · '.($a->link?->name ?: 'Appointment'),
            'description' => implode("\n", array_filter([
                $a->staff ? 'With: '.$a->staff->name : null,
                $a->contact?->plusNumber() ? 'Phone: '.$a->contact->plusNumber() : null,
                $a->contact?->email ? 'E-mail: '.$a->contact->email : null,
                $a->notes ? "\n".$a->notes : null,
            ])),
            'start' => $at($a->starts_at), 'end' => $at($a->ends_at),
            // Colleagues' appointments are shown, but don't make the calendar's owner look busy.
            'transparency' => $ownerId && $a->staff_member_id !== $ownerId ? 'transparent' : 'opaque',
        ];
    }

    /**
     * Busy times in Google of a staff member: in their own calendar when set, else in the main one when it is theirs.
     * Booking goes on without them when Google doesn't answer.
     *
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    public function busy(StaffMember $staff, Carbon $from, Carbon $to): array
    {
        $account = $this->accounts->account(OAuthAccountService::GOOGLE_CALENDAR);
        $calendar = $staff->google_calendar_id ?: (($account?->settings['staff_member_id'] ?? null) === $staff->id ? 'primary' : null);
        if (! $account || ! $calendar) {
            return [];
        }
        $key = Tenant::id().'|'.$calendar.'|'.$from->timestamp.'|'.$to->timestamp;

        return $this->seen[$key] ??= $this->ask($account, $calendar, $from, $to);
    }

    /**
     * Can the connected Google account see and change this calendar? Uses the events list (calendar.events scope), whose
     * answer says the account's access role, so no extra permission is needed.
     *
     * @return array{calendar_id: string, name: ?string, access_role: string, writable: bool, account: ?string}
     */
    public function verify(string $calendarId): array
    {
        $account = $this->accounts->accountOrFail(OAuthAccountService::GOOGLE_CALENDAR);
        $res = $this->accounts->request($account, 'GET', self::API.'/calendars/'.rawurlencode($calendarId).'/events', ['timeout' => 10, 'query' => ['maxResults' => 1]]);
        if (in_array($res->status(), [403, 404], true)) {
            return ['calendar_id' => $calendarId, 'name' => null, 'access_role' => 'none', 'writable' => false, 'account' => $account->name];
        }
        if (! $res->successful()) {
            throw new ConnectorException('Google Calendar: '.($res->json('error.message') ?? 'the request failed ('.$res->status().').'), 502);
        }
        $role = (string) ($res->json('accessRole') ?? 'none');

        return ['calendar_id' => $calendarId, 'name' => $res->json('summary'), 'access_role' => $role, 'writable' => in_array($role, ['owner', 'writer'], true), 'account' => $account->name];
    }

    private function ask($account, string $calendar, Carbon $from, Carbon $to): array
    {
        try {
            $res = $this->accounts->request($account, 'POST', self::API.'/freeBusy', ['timeout' => 6, 'json' => [
                'timeMin' => $from->copy()->utc()->toIso8601ZuluString(), 'timeMax' => $to->copy()->utc()->toIso8601ZuluString(), 'items' => [['id' => $calendar]],
            ]]);
            if (! $res->successful()) {
                throw new ConnectorException((string) ($res->json('error.message') ?? $res->status()));
            }
            $answer = $res->json('calendars') ?? [];
            $one = $answer[$calendar] ?? (count($answer) === 1 ? reset($answer) : []); // calendar ids hold dots, so no dotted json() path
            if (! empty($one['errors'])) {
                throw new ConnectorException((string) ($one['errors'][0]['reason'] ?? 'calendar not readable'));
            }

            return array_map(fn ($b) => [Carbon::parse($b['start']), Carbon::parse($b['end'])], $one['busy'] ?? []);
        } catch (\Throwable $e) {
            Log::warning('[Google Calendar] busy times not read', ['account_id' => $account->id, 'error' => $e->getMessage()]);

            return [];
        }
    }
}
