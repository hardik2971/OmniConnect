<?php

namespace App\Services\Connectors;

use App\Models\Appointment;
use App\Models\StaffMember;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/** Puts appointments into the connected Google Calendar, and keeps its owner from being booked when they are busy there. */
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
        $url = self::API.'/calendars/primary/events';
        if ($appointment->status === 'cancelled') {
            $res = $this->accounts->request($account, 'DELETE', $url.'/'.$id);
            $done = in_array($res->status(), [204, 200, 404, 410], true);
        } else {
            $event = $this->event($appointment, $account->settings['staff_member_id'] ?? null);
            $res = $this->accounts->request($account, 'PUT', $url.'/'.$id, ['json' => $event]);
            if ($res->status() === 404) {
                $res = $this->accounts->request($account, 'POST', $url, ['json' => ['id' => $id] + $event]);
            }
            $done = $res->successful();
        }
        $error = $done ? null : 'Google Calendar: '.($res->json('error.message') ?? 'the request failed ('.$res->status().').');
        $account->update(['last_error' => $error] + ($done ? ['last_synced_at' => now()] : []));
        if ($error) {
            throw new ConnectorException($error, 422);
        }
    }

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
     * Busy times in Google of the staff member whose calendar this is. Booking goes on without them when Google doesn't answer.
     *
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    public function busy(StaffMember $staff, Carbon $from, Carbon $to): array
    {
        $account = $this->accounts->account(OAuthAccountService::GOOGLE_CALENDAR);
        if (! $account || ($account->settings['staff_member_id'] ?? null) !== $staff->id) {
            return [];
        }
        $key = Tenant::id().'|'.$from->timestamp.'|'.$to->timestamp;

        return $this->seen[$key] ??= $this->ask($account, $from, $to);
    }

    private function ask($account, Carbon $from, Carbon $to): array
    {
        try {
            $res = $this->accounts->request($account, 'POST', self::API.'/freeBusy', ['timeout' => 6, 'json' => [
                'timeMin' => $from->copy()->utc()->toIso8601ZuluString(), 'timeMax' => $to->copy()->utc()->toIso8601ZuluString(), 'items' => [['id' => 'primary']],
            ]]);
            if (! $res->successful()) {
                throw new ConnectorException((string) ($res->json('error.message') ?? $res->status()));
            }

            return array_map(fn ($b) => [Carbon::parse($b['start']), Carbon::parse($b['end'])], $res->json('calendars.primary.busy') ?? []);
        } catch (\Throwable $e) {
            Log::warning('[Google Calendar] busy times not read', ['account_id' => $account->id, 'error' => $e->getMessage()]);

            return [];
        }
    }
}
