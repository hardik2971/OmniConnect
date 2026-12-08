<?php

namespace App\Services\Inbox;

use App\Models\Business;
use App\Models\BusinessHours;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Carbon;

/**
 * Business working hours + away message. Stored config: { timezone, enabled, days: [{day, enabled, start, end}] }.
 * Outside working hours an inbound customer message gets the away message (at most once per 12h per chat).
 */
class BusinessHoursService
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public const AWAY_COOLDOWN_HOURS = 12;

    public function get(string $businessId): array
    {
        $row = BusinessHours::where('business_id', $businessId)->first();
        $tz = Business::find($businessId)?->timezone ?: config('app.timezone');

        return $this->format($row?->working_hours_config, $row?->away_message, $tz);
    }

    public function save(string $businessId, array $data): array
    {
        $tz = $data['timezone'] ?? Business::find($businessId)?->timezone ?? config('app.timezone');
        $config = $this->normalise($data, $tz);
        BusinessHours::updateOrCreate(['business_id' => $businessId], [
            'working_hours_config' => $config,
            'away_message' => isset($data['away_message']) ? (trim((string) $data['away_message']) ?: null) : null,
        ]);

        return $this->get($businessId);
    }

    public function format(?array $config, ?string $awayMessage, string $tz): array
    {
        $config = $this->normalise($config ?? [], $tz);

        return $config + ['away_message' => $awayMessage];
    }

    /** Accepts the list shape [{day,enabled,start,end}] or the keyed legacy shape {Monday:{open, ranges:[{from,to}]}}. */
    public function normalise(array $data, string $tz): array
    {
        $byDay = [];
        $days = $data['days'] ?? [];
        foreach ((array) $days as $k => $d) {
            if (! is_array($d)) {
                continue;
            }
            $day = strtolower((string) ($d['day'] ?? (is_string($k) ? $k : '')));
            if (! in_array($day, self::DAYS, true)) {
                continue;
            }
            $start = $d['start'] ?? ($d['ranges'][0]['from'] ?? '09:00');
            $end = $d['end'] ?? ($d['ranges'][0]['to'] ?? '18:00');
            $byDay[$day] = [
                'day' => $day,
                'enabled' => (bool) ($d['enabled'] ?? $d['open'] ?? false),
                'start' => $this->time($start, '09:00'),
                'end' => $this->time($end, '18:00'),
            ];
        }
        $out = [];
        foreach (self::DAYS as $day) {
            $out[] = $byDay[$day] ?? ['day' => $day, 'enabled' => ! in_array($day, ['saturday', 'sunday'], true), 'start' => '09:00', 'end' => '18:00'];
        }

        $timezone = (string) ($data['timezone'] ?? $tz);
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = $tz;
        }

        return ['timezone' => $timezone, 'enabled' => (bool) ($data['enabled'] ?? false), 'days' => $out];
    }

    public function isWithinWorkingHours(array $config, ?Carbon $at = null): bool
    {
        if (empty($config['enabled'])) {
            return true;
        }
        $local = ($at ?? now())->copy()->timezone($config['timezone'] ?? config('app.timezone'));
        $day = strtolower($local->englishDayOfWeek);
        $entry = collect($config['days'] ?? [])->firstWhere('day', $day);
        if (! $entry || ! $entry['enabled']) {
            return false;
        }
        $now = $local->format('H:i');
        $start = $entry['start'];
        $end = $entry['end'];

        // Overnight ranges (e.g. 22:00–06:00) wrap around midnight.
        return $start <= $end ? ($now >= $start && $now < $end) : ($now >= $start || $now < $end);
    }

    /** Sends the away message for an inbound message received outside working hours. */
    public function maybeSendAwayMessage(Conversation $conversation, Message $inbound): ?Message
    {
        $row = BusinessHours::where('business_id', $conversation->business_id)->first();
        if (! $row || ! trim((string) $row->away_message)) {
            return null;
        }
        $tz = Business::find($conversation->business_id)?->timezone ?: config('app.timezone');
        $config = $this->normalise($row->working_hours_config ?? [], $tz);
        if ($this->isWithinWorkingHours($config, $inbound->created_at)) {
            return null;
        }
        $recent = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')
            ->where('created_at', '>=', now()->subHours(self::AWAY_COOLDOWN_HOURS))
            ->where('payload', 'like', '%"away_message":true%')->exists();
        if ($recent) {
            return null;
        }

        return app(OutboundMessageService::class)->sendText($conversation, trim($row->away_message), null, 'bot', ['payload' => ['away_message' => true]]);
    }

    private function time(mixed $v, string $fallback): string
    {
        $v = trim((string) $v);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : (preg_match('/^(\d):([0-5]\d)$/', $v, $m) ? '0'.$m[1].':'.$m[2] : $fallback);
    }
}
