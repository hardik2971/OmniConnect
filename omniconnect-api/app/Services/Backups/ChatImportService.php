<?php

namespace App\Services\Backups;

use App\Services\Analytics\AnalyticsSupport;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use ZipArchive;

/**
 * Imports a WhatsApp "Export chat" history into one contact's conversation
 * (port of services/chat-import.service.ts). The reference client parses the .txt and posts
 * `messages[]`; we accept that payload and, additionally, the raw `.txt` / `.zip` export which
 * is parsed server-side (Android "d/m/y, h:mm - Name: text" and iOS "[d/m/y, h:mm:ss] Name: text").
 * Messages are de-duplicated with a deterministic client_message_id, so re-imports are idempotent.
 */
class ChatImportService
{
    public const MAX_WINDOW_MONTHS = 2;

    public static function rules(): array
    {
        $iso = 'regex:/^\d{4}-\d{2}-\d{2}$/';

        return [
            'country_code' => ['required', 'string', 'min:1', 'max:10'],
            'contact_no' => ['required', 'string', 'min:4', 'max:20'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'self_participant' => ['required', 'string', 'min:1', 'max:100'],
            'date_from' => ['required', 'string', $iso],
            'date_to' => ['required', 'string', $iso],
            'date_order' => ['sometimes', 'nullable', 'in:dmy,mdy,auto'],
            'file' => ['required_without:messages', 'file', 'max:20480'],
            'messages' => ['required_without:file', 'array', 'min:1', 'max:50000'],
            'messages.*.timestamp' => ['required', 'string', 'min:1'],
            'messages.*.date' => ['required', 'string', $iso],
            'messages.*.sender' => ['required', 'string', 'min:1', 'max:100'],
            'messages.*.text' => ['present', 'nullable', 'string'],
        ];
    }

    /** @return array{conversation_id: string, contact_id: string, imported: array{messages: int}, skipped: array{duplicates: int}} */
    public function import(array $payload, ?UploadedFile $file = null): array
    {
        $businessId = Tenant::idOrFail();
        $zone = AnalyticsSupport::businessZone($businessId);
        $digits = preg_replace('/\D/', '', (string) $payload['contact_no']);
        $cc = preg_replace('/\D/', '', (string) $payload['country_code']);
        if ($digits === '') {
            throw new BadRequestHttpException('A valid contact number is required');
        }

        $this->assertWindow($payload['date_from'], $payload['date_to'], $zone);

        $messages = $file ? $this->parseFile($file, $zone, $payload['date_order'] ?? 'auto') : ($payload['messages'] ?? []);
        if (! $messages) {
            throw new BadRequestHttpException('The chat file contains no messages');
        }
        $inWindow = array_values(array_filter($messages, fn ($m) => ($m['date'] ?? '') >= $payload['date_from'] && ($m['date'] ?? '') <= $payload['date_to']));
        if (! $inWindow) {
            throw new BadRequestHttpException('No messages in the chat file fall within the selected date range');
        }

        $contact = DB::table('contacts')->where('business_id', $businessId)
            ->where(fn ($q) => $q->where('wa_id', $cc.$digits)
                ->orWhere(fn ($q2) => $q2->where('phone', $digits)->whereIn('country_code', [$cc, '+'.$cc])))
            ->first(['id']);
        if (! $contact) {
            throw new BadRequestHttpException('Contact not found — add this number to your contacts first');
        }

        return DB::transaction(function () use ($businessId, $contact, $inWindow, $payload) {
            // Newest existing thread wins so imported history joins the conversation agents see.
            $conversationId = DB::table('conversations')->where('business_id', $businessId)->where('contact_id', $contact->id)
                ->where('channel', 'whatsapp')->orderByDesc('created_at')->value('id');
            if ($conversationId) {
                DB::table('conversations')->where('id', $conversationId)->update(['deleted_at' => null, 'history_from' => null]);
            } else {
                $conversationId = (string) Str::uuid();
                DB::table('conversations')->insert([
                    'id' => $conversationId, 'business_id' => $businessId, 'contact_id' => $contact->id,
                    'channel' => 'whatsapp', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $self = trim((string) $payload['self_participant']);
            $rows = [];
            foreach ($inWindow as $msg) {
                try {
                    $when = CarbonImmutable::parse((string) $msg['timestamp'])->utc();
                } catch (\Throwable) {
                    continue;
                }
                $outbound = trim((string) $msg['sender']) === $self;
                $direction = $outbound ? 'outbound' : 'inbound';
                $text = trim((string) ($msg['text'] ?? ''));
                $key = 'txt_'.sha1("{$conversationId}|{$msg['timestamp']}|{$direction}|{$text}");
                if (isset($rows[$key])) {
                    continue; // same message twice in one minute of the export
                }
                $rows[$key] = [
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'conversation_id' => $conversationId,
                    'client_message_id' => $key,
                    'direction' => $direction,
                    'type' => 'text',
                    'text' => $text,
                    'sender_type' => $outbound ? 'user' : 'contact',
                    'status' => $outbound ? 'read' : 'received',
                    'created_at' => $when->format('Y-m-d H:i:s.u'),
                    'updated_at' => now()->format('Y-m-d H:i:s.u'),
                ];
            }

            $existing = [];
            foreach (array_chunk(array_keys($rows), 1000) as $chunk) {
                $existing = array_merge($existing, DB::table('messages')->where('business_id', $businessId)
                    ->whereIn('client_message_id', $chunk)->pluck('client_message_id')->all());
            }
            $fresh = array_values(array_diff_key($rows, array_flip($existing)));
            foreach (array_chunk($fresh, 500) as $chunk) {
                DB::table('messages')->insert($chunk);
            }

            return [
                'conversation_id' => $conversationId,
                'contact_id' => $contact->id,
                'imported' => ['messages' => count($fresh)],
                'skipped' => ['duplicates' => count($inWindow) - count($fresh)],
            ];
        });
    }

    /** Window: from ≤ to, to ≤ today (+1 day slack), from ≥ two months back (−1 day slack). */
    private function assertWindow(string $from, string $to, string $zone): void
    {
        if ($from > $to) {
            throw new BadRequestHttpException('The start date must not be after the end date');
        }
        $today = CarbonImmutable::now($zone)->startOfDay();
        if ($to > $today->addDay()->toDateString()) {
            throw new BadRequestHttpException('The date range must not extend past today');
        }
        if ($from < $today->subMonthsNoOverflow(self::MAX_WINDOW_MONTHS)->subDay()->toDateString()) {
            throw new BadRequestHttpException('The date range must fall within the last '.self::MAX_WINDOW_MONTHS.' months');
        }
    }

    // ── Server-side parsing of a WhatsApp export ─────────────────────────────

    /** @return array<int, array{timestamp: string, date: string, sender: string, text: string}> */
    public function parseFile(UploadedFile $file, string $zone, string $order = 'auto'): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'zip') {
            $zip = new ZipArchive;
            if ($zip->open($file->getRealPath()) !== true) {
                throw new BadRequestHttpException('The chat archive could not be read.');
            }
            $text = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.txt')) {
                    $text = $zip->getFromIndex($i);
                    break;
                }
            }
            $zip->close();
            if ($text === null || $text === false) {
                throw new BadRequestHttpException('The chat archive does not contain a .txt export.');
            }
        } elseif ($ext === 'txt') {
            $text = (string) file_get_contents($file->getRealPath());
        } else {
            throw new BadRequestHttpException('Only WhatsApp .txt or .zip chat exports are supported.');
        }

        return $this->parseText($text, $zone, $order);
    }

    public function parseText(string $text, string $zone, string $order = 'auto'): array
    {
        $text = str_replace(["\r\n", "\r", "\u{200E}", "\u{200F}", "\u{202F}", "\u{00A0}"], ["\n", "\n", '', '', ' ', ' '], $text);
        $text = preg_replace('/^\x{FEFF}/u', '', $text);
        $pattern = '/^\[?(\d{1,4})[\/.\-](\d{1,2})[\/.\-](\d{2,4}),?\s+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp]\.?[Mm]\.?)?\]?\s*(?:-\s*)?([^:]+?):\s(.*)$/u';

        $raw = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match($pattern, $line, $m)) {
                $raw[] = ['p' => [(int) $m[1], (int) $m[2], (int) $m[3]], 'h' => (int) $m[4], 'i' => (int) $m[5], 's' => (int) ($m[6] ?: 0),
                    'ampm' => strtolower(str_replace('.', '', $m[7] ?? '')), 'sender' => trim($m[8]), 'text' => $m[9]];
            } elseif ($raw && trim($line) !== '' && ! preg_match('/^\[?\d{1,4}[\/.\-]\d{1,2}[\/.\-]\d{2,4},/', $line)) {
                $raw[count($raw) - 1]['text'] .= "\n".$line; // multi-line message continuation
            }
        }

        if ($order === 'auto' || ! $order) {
            $order = 'dmy';
            foreach ($raw as $r) {
                if ($r['p'][0] <= 31 && $r['p'][1] > 12) {
                    $order = 'mdy';
                    break;
                }
                if ($r['p'][0] > 12) {
                    break;
                }
            }
        }

        $out = [];
        foreach ($raw as $r) {
            [$a, $b, $c] = $r['p'];
            if ($a > 31) {
                [$y, $mo, $d] = [$a, $b, $c]; // y/m/d
            } else {
                [$d, $mo] = $order === 'mdy' ? [$b, $a] : [$a, $b];
                $y = $c < 100 ? 2000 + $c : $c;
            }
            $h = $r['h'];
            if ($r['ampm'] === 'pm' && $h < 12) {
                $h += 12;
            } elseif ($r['ampm'] === 'am' && $h === 12) {
                $h = 0;
            }
            if (! checkdate($mo, $d, $y)) {
                continue;
            }
            $local = CarbonImmutable::create($y, $mo, $d, $h, $r['i'], $r['s'], $zone);
            $out[] = ['timestamp' => $local->toIso8601String(), 'date' => $local->toDateString(), 'sender' => $r['sender'], 'text' => $r['text']];
        }

        return $out;
    }
}
