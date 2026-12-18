<?php

namespace App\Services\Backups;

use App\Mail\Reports\ChatExportMail;
use App\Models\Business;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use ZipArchive;

/**
 * Encrypted conversation backups (port of services/import-export.service.ts).
 *
 * ZIP layout: metadata.encrypted + conversations/<id>.encrypted, each a JSON {iv, data} where
 * data = hex(AES-256-CBC(JSON payload)) with a key derived from APP_KEY (the reference used a
 * hard-coded key). Each conversation payload carries the raw conversation row plus its contact,
 * assignee, tags, notes and messages (with media / template refs). Import is restricted to the
 * business that exported the backup; modes: merge (skip existing messages) | replace (wipe first).
 */
class BackupService
{
    public const MODE_MERGE = 'merge';

    public const MODE_REPLACE = 'replace';

    private const CIPHER = 'aes-256-cbc';

    private const FORMAT_VERSION = 1;

    /** Workspace parts a backup can carry. "conversations" includes messages, notes and conversation tags. */
    public const MODULES = ['conversations', 'contacts', 'tags', 'canned_responses', 'text_materials'];

    /** Record modules (everything except conversations): table + natural key used to match existing rows. */
    private const RECORD_MODULES = [
        'tags' => ['table' => 'tags', 'key' => 'name'],
        'contacts' => ['table' => 'contacts', 'key' => 'wa_id'],
        'canned_responses' => ['table' => 'canned_responses', 'key' => 'title'],
        'text_materials' => ['table' => 'text_materials', 'key' => 'title'],
    ];

    private function key(): string
    {
        return hash('sha256', 'omniconnect-backup|'.config('app.key'), true);
    }

    /** @return array{iv: string, data: string} */
    public function encrypt(mixed $payload): array
    {
        $iv = random_bytes(16);
        $cipher = openssl_encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE), self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv);

        return ['iv' => bin2hex($iv), 'data' => bin2hex($cipher)];
    }

    public function decrypt(string $data, string $iv): mixed
    {
        $plain = @openssl_decrypt((string) @hex2bin($data), self::CIPHER, $this->key(), OPENSSL_RAW_DATA, (string) @hex2bin($iv));
        if ($plain === false) {
            throw new BadRequestHttpException('Invalid backup file: it could not be decrypted. This backup may be corrupted or from another installation.');
        }

        return json_decode($plain, true);
    }

    // ── Export ──────────────────────────────────────────────────────────────

    /**
     * Builds the encrypted ZIP; optionally e-mails it. $modules limits what is included
     * (default: conversations only, the legacy behaviour). @return array{filename: string, path: string, summary: array}
     */
    public function export(?string $email = null, ?array $modules = null): array
    {
        $businessId = Tenant::idOrFail();
        $business = Business::query()->findOrFail($businessId);
        $modules = array_values(array_intersect(self::MODULES, $modules ?: ['conversations']));

        $conversations = in_array('conversations', $modules, true)
            ? DB::table('conversations')->where('business_id', $businessId)->whereNull('deleted_at')->orderBy('created_at')->get()
            : collect();
        $date = now()->format('Y-m-d');
        $slug = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim((string) $business->name)) ?: 'backup';
        $filename = "whatsapp_backup_{$slug}_{$date}_".Str::lower(Str::random(6)).'.zip';
        $relative = "backups/{$businessId}/{$filename}";
        Storage::disk('local')->makeDirectory("backups/{$businessId}");
        $this->pruneOldExports($businessId);
        $path = Storage::disk('local')->path($relative);

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the backup archive.');
        }

        $totalMessages = 0;
        foreach ($conversations->chunk(200) as $chunk) {
            $ids = $chunk->pluck('id')->all();
            $contacts = DB::table('contacts')->whereIn('id', $chunk->pluck('contact_id')->unique()->all())->get()->keyBy('id');
            $assignees = DB::table('users')->whereIn('id', $chunk->pluck('assignee_id')->filter()->unique()->all())->get(['id', 'name', 'email'])->keyBy('id');
            $tags = DB::table('conversation_tag as ct')->join('tags as t', 't.id', '=', 'ct.tag_id')
                ->whereIn('ct.conversation_id', $ids)->get(['ct.conversation_id', 't.id', 't.name', 't.color'])->groupBy('conversation_id');
            $notes = Schema::hasTable('conversation_notes')
                ? DB::table('conversation_notes')->whereIn('conversation_id', $ids)->orderBy('created_at')->get()->groupBy('conversation_id')
                : collect();
            $messages = DB::table('messages')->whereIn('conversation_id', $ids)->orderBy('created_at')->get();
            $media = DB::table('media_uploads')->whereIn('id', $messages->pluck('media_id')->filter()->unique()->all())->get()->keyBy('id');
            $templates = DB::table('message_templates')->whereIn('id', $messages->pluck('template_id')->filter()->unique()->all())
                ->get(['id', 'name', 'language', 'category', 'meta_template_id', 'components'])->keyBy('id');
            $messages = $messages->groupBy('conversation_id');

            foreach ($chunk as $conv) {
                $convMessages = $messages->get($conv->id, collect());
                $totalMessages += $convMessages->count();
                $payload = [
                    'conversation' => (array) $conv,
                    'contact' => ($c = $contacts->get($conv->contact_id)) ? (array) $c : null,
                    'assignee' => ($a = $assignees->get($conv->assignee_id)) ? (array) $a : null,
                    'tags' => $tags->get($conv->id, collect())->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'color' => $t->color])->values()->all(),
                    'notes' => $notes->get($conv->id, collect())->map(fn ($n) => (array) $n)->values()->all(),
                    'messages' => $convMessages->map(fn ($m) => [
                        'message' => (array) $m,
                        'media' => $m->media_id && ($md = $media->get($m->media_id)) ? (array) $md : null,
                        'template' => $m->template_id && ($tp = $templates->get($m->template_id)) ? (array) $tp : null,
                    ])->values()->all(),
                ];
                $zip->addFromString("conversations/{$conv->id}.encrypted", json_encode($this->encrypt($payload)));
            }
        }

        $summary = ['totalConversations' => $conversations->count(), 'totalMessages' => $totalMessages];
        foreach (self::RECORD_MODULES as $module => $def) {
            if (! in_array($module, $modules, true) || ! Schema::hasTable($def['table'])) {
                continue;
            }
            $rows = DB::table($def['table'])->where('business_id', $businessId)->orderBy('created_at')->get()->map(fn ($r) => (array) $r);
            if ($module === 'contacts') {
                $tagNames = DB::table('contact_tag as ct')->join('tags as t', 't.id', '=', 'ct.tag_id')
                    ->where('t.business_id', $businessId)->get(['ct.contact_id', 't.name'])->groupBy('contact_id');
                $rows = $rows->map(fn ($r) => $r + ['_tags' => $tagNames->get($r['id'], collect())->pluck('name')->values()->all()]);
            }
            $zip->addFromString("modules/{$module}.encrypted", json_encode($this->encrypt($rows->values()->all())));
            $summary['total'.Str::studly($module)] = $rows->count();
        }
        $zip->addFromString('metadata.encrypted', json_encode($this->encrypt([
            'modules' => $modules,
            'version' => self::FORMAT_VERSION,
            'business_id' => $businessId,
            'wabaId' => $businessId,
            'exported_at' => now()->toIso8601ZuluString(),
            'summary' => $summary,
        ])));
        $zip->close();

        if ($email) {
            try {
                Mail::to($email)->queue(new ChatExportMail(
                    $filename, $path, now()->setTimezone($business->timezone ?: 'UTC')->format('M j, Y, h:i A'), (string) $business->business_code
                ));
            } catch (\Throwable $e) {
                Log::error('Failed to queue chat export email.', ['business_id' => $businessId, 'error' => $e->getMessage()]);
            }
        }

        return ['filename' => $filename, 'path' => $path, 'summary' => $summary];
    }

    /** Exports kept for the e-mail attachment are removed after a day. */
    private function pruneOldExports(string $businessId): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files("backups/{$businessId}") as $file) {
            if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }

    // ── Import ──────────────────────────────────────────────────────────────

    /** @return array{imported: array{conversations: int, messages: int, notes: int}, skipped: array{messages: int}} */
    public function import(string $zipPath, string $mode = self::MODE_MERGE): array
    {
        $businessId = Tenant::idOrFail();
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new BadRequestHttpException('Invalid backup file: not a readable ZIP archive.');
        }

        try {
            $metaRaw = $zip->getFromName('metadata.encrypted');
            if ($metaRaw === false) {
                throw new BadRequestHttpException('Invalid backup file: missing metadata. This backup may be corrupted.');
            }
            $metaEnc = json_decode($metaRaw, true);
            $meta = $this->decrypt((string) ($metaEnc['data'] ?? ''), (string) ($metaEnc['iv'] ?? ''));
            $sourceBusiness = $meta['business_id'] ?? $meta['wabaId'] ?? null;
            if (! $sourceBusiness) {
                throw new BadRequestHttpException('Invalid backup file: missing business ID. This backup may be corrupted or from an older version.');
            }
            if ($sourceBusiness !== $businessId) {
                throw new BadRequestHttpException('Security Check Failed: This backup was exported from a different WhatsApp account. '
                    .'You can only import backups from the same account that exported them. Importing backups across accounts is not allowed.');
            }

            $entries = [];
            $records = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_starts_with($name, 'conversations/') && str_ends_with($name, '.encrypted')) {
                    $entries[] = $name;
                } elseif (preg_match('#^modules/([a-z_]+)\.encrypted$#', $name, $m) && isset(self::RECORD_MODULES[$m[1]])) {
                    $enc = json_decode((string) $zip->getFromName($name), true);
                    $records[$m[1]] = $this->decrypt((string) ($enc['data'] ?? ''), (string) ($enc['iv'] ?? ''));
                }
            }
            if (! $entries && ! $records) {
                throw new BadRequestHttpException('Invalid backup file: no conversation files found');
            }

            $payloads = [];
            foreach ($entries as $name) {
                $enc = json_decode((string) $zip->getFromName($name), true);
                $payloads[] = $this->decrypt((string) ($enc['data'] ?? ''), (string) ($enc['iv'] ?? ''));
            }
        } finally {
            $zip->close();
        }

        return DB::transaction(function () use ($payloads, $records, $businessId, $mode) {
            if ($mode === self::MODE_REPLACE && $payloads) {
                $convIds = DB::table('conversations')->where('business_id', $businessId)->pluck('id');
                foreach ($convIds->chunk(500) as $chunk) {
                    DB::table('messages')->whereIn('conversation_id', $chunk->all())->delete();
                }
                DB::table('conversations')->where('business_id', $businessId)->delete();
            }

            $result = ['imported' => ['conversations' => 0, 'messages' => 0, 'notes' => 0], 'skipped' => ['messages' => 0]];
            // Records first (tags before contacts) so conversations re-link to restored contacts.
            foreach (array_keys(self::RECORD_MODULES) as $module) {
                if (isset($records[$module]) && is_array($records[$module])) {
                    $this->importRecords($module, $records[$module], $businessId, $mode, $result);
                }
            }
            foreach ($payloads as $payload) {
                if (! is_array($payload) || empty($payload['conversation']['id'])) {
                    continue;
                }
                $this->importConversation($payload, $businessId, $mode, $result);
            }

            return $result;
        });
    }

    /** Restores one record module: match by id or natural key; replace mode updates matches, merge skips them. */
    private function importRecords(string $module, array $rows, string $businessId, string $mode, array &$result): void
    {
        ['table' => $table, 'key' => $key] = self::RECORD_MODULES[$module];
        if (! Schema::hasTable($table)) {
            return;
        }
        $result['imported'][$module] = 0;
        $result['skipped'][$module] = 0;

        foreach ($rows as $data) {
            if (! is_array($data) || empty($data['id']) || ! isset($data[$key]) || $data[$key] === '') {
                continue;
            }
            $tagNames = $data['_tags'] ?? [];
            if (! empty($data['created_by']) && ! DB::table('users')->where('id', $data['created_by'])->exists()) {
                $data['created_by'] = null;
            }
            // A quick reply's file is not in the backup: keep the link only when the file is in this workspace.
            if (! empty($data['media_id']) && ! DB::table('media_uploads')->where('id', $data['media_id'])->where('business_id', $businessId)->exists()) {
                $data['media_id'] = null;
            }
            $existing = DB::table($table)->where('business_id', $businessId)
                ->where(fn ($q) => $q->where('id', $data['id'])->orWhere($key, $data[$key]))->first(['id']);
            $row = $this->row($table, $data, $businessId);
            unset($row['id']);

            if ($existing) {
                if ($mode !== self::MODE_REPLACE) {
                    $result['skipped'][$module]++;

                    continue;
                }
                $row['updated_at'] = now();
                DB::table($table)->where('id', $existing->id)->update($row);
                $id = $existing->id;
            } else {
                // An id held by another tenant is never reused.
                $id = DB::table($table)->where('id', $data['id'])->exists() ? (string) Str::uuid() : $data['id'];
                DB::table($table)->insert(['id' => $id] + $row);
            }
            $result['imported'][$module]++;

            if ($module === 'contacts' && is_array($tagNames)) {
                foreach ($tagNames as $name) {
                    $tagId = DB::table('tags')->where('business_id', $businessId)->where('name', (string) $name)->value('id');
                    if ($tagId && ! DB::table('contact_tag')->where('contact_id', $id)->where('tag_id', $tagId)->exists()) {
                        DB::table('contact_tag')->insert(['contact_id' => $id, 'tag_id' => $tagId]);
                    }
                }
            }
        }
    }

    /** Keep only columns that exist in the current schema; force tenant + JSON-encode arrays. */
    private function row(string $table, array $data, string $businessId): array
    {
        static $columns = [];
        $columns[$table] ??= array_flip(Schema::getColumnListing($table));
        $data = array_intersect_key($data, $columns[$table]);
        if (isset($columns[$table]['business_id'])) {
            $data['business_id'] = $businessId;
        }

        return array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $data);
    }

    private function importConversation(array $p, string $businessId, string $mode, array &$result): void
    {
        $conv = $p['conversation'];
        $contactId = $this->ensureContact($p['contact'] ?? null, $conv['contact_id'] ?? null, $businessId);
        if (! $contactId) {
            return;
        }
        $conv['contact_id'] = $contactId;

        if (! empty($conv['assignee_id']) && ! DB::table('business_user')->where('business_id', $businessId)->where('user_id', $conv['assignee_id'])->exists()) {
            $conv['assignee_id'] = null;
        }
        if (! empty($conv['team_id']) && ! DB::table('teams')->where('business_id', $businessId)->where('id', $conv['team_id'])->exists()) {
            $conv['team_id'] = null;
        }
        foreach (['first_response_by', 'resolved_by'] as $userCol) {
            if (! empty($conv[$userCol]) && ! DB::table('users')->where('id', $conv[$userCol])->exists()) {
                $conv[$userCol] = null;
            }
        }

        $channel = $conv['channel'] ?? 'whatsapp';
        $existing = DB::table('conversations')->where('business_id', $businessId)->where('id', $conv['id'])->first()
            ?? DB::table('conversations')->where('business_id', $businessId)->where('contact_id', $contactId)->where('channel', $channel)->first();
        $conversationId = $existing->id ?? $conv['id'];
        $row = $this->row('conversations', $conv, $businessId);
        unset($row['id']);
        $row['updated_at'] = now();
        $row['deleted_at'] = $row['history_from'] = null; // an imported chat is shown with all its messages
        if ($existing) {
            DB::table('conversations')->where('id', $conversationId)->update($row);
        } elseif (DB::table('conversations')->where('id', $conv['id'])->exists()) {
            return; // id taken by another tenant — never overwrite foreign rows
        } else {
            DB::table('conversations')->insert(['id' => $conversationId] + $row);
        }
        $result['imported']['conversations']++;

        foreach ($p['tags'] ?? [] as $tag) {
            $name = trim((string) ($tag['name'] ?? $tag['tag'] ?? ''));
            if ($name === '') {
                continue;
            }
            $tagId = DB::table('tags')->where('business_id', $businessId)->where('name', $name)->value('id');
            if (! $tagId) {
                $tagId = (string) Str::uuid();
                DB::table('tags')->insert(['id' => $tagId, 'business_id' => $businessId, 'name' => mb_substr($name, 0, 100),
                    'color' => $tag['color'] ?? '#10b981', 'created_at' => now(), 'updated_at' => now()]);
            }
            if (! DB::table('conversation_tag')->where('conversation_id', $conversationId)->where('tag_id', $tagId)->exists()) {
                DB::table('conversation_tag')->insert($this->row('conversation_tag', [
                    'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'tag_id' => $tagId,
                    'created_at' => now(), 'updated_at' => now(),
                ], $businessId));
            }
        }

        if (Schema::hasTable('conversation_notes')) {
            foreach ($p['notes'] ?? [] as $note) {
                if (empty($note['id']) || DB::table('conversation_notes')->where('id', $note['id'])->exists()) {
                    continue;
                }
                if (! empty($note['user_id']) && ! DB::table('users')->where('id', $note['user_id'])->exists()) {
                    $note['user_id'] = null;
                }
                $note['conversation_id'] = $conversationId;
                DB::table('conversation_notes')->insert($this->row('conversation_notes', $note, $businessId));
                $result['imported']['notes']++;
            }
        }

        foreach ($p['messages'] ?? [] as $entry) {
            $msg = $entry['message'] ?? $entry;
            if (empty($msg['id'])) {
                continue;
            }
            $exists = DB::table('messages')->where('id', $msg['id'])->first(['id', 'business_id']);
            if ($exists && ($mode === self::MODE_MERGE || $exists->business_id !== $businessId)) {
                $result['skipped']['messages']++;

                continue;
            }
            $msg['conversation_id'] = $conversationId;
            $msg['media_id'] = $this->ensureMedia($entry['media'] ?? null, $msg['media_id'] ?? null, $businessId);
            if (! empty($msg['template_id']) && ! DB::table('message_templates')->where('business_id', $businessId)->where('id', $msg['template_id'])->exists()) {
                $msg['template_id'] = null;
            }
            if (! empty($msg['client_message_id']) && DB::table('messages')->where('business_id', $businessId)
                ->where('client_message_id', $msg['client_message_id'])->where('id', '!=', $msg['id'])->exists()) {
                $msg['client_message_id'] = null;
            }
            foreach (['sender_id', 'pinned_by'] as $userCol) {
                if (! empty($msg[$userCol]) && ! DB::table('users')->where('id', $msg[$userCol])->exists()) {
                    $msg[$userCol] = null;
                }
            }
            $row = $this->row('messages', $msg, $businessId);
            if ($exists) {
                DB::table('messages')->where('id', $msg['id'])->update($row);
            } else {
                DB::table('messages')->insert($row);
            }
            $result['imported']['messages']++;
        }
    }

    private function ensureContact(?array $contact, ?string $contactId, string $businessId): ?string
    {
        if ($contactId && DB::table('contacts')->where('business_id', $businessId)->where('id', $contactId)->exists()) {
            return $contactId;
        }
        if (! $contact) {
            return null;
        }
        $waId = preg_replace('/\D/', '', (string) ($contact['wa_id'] ?? (($contact['country_code'] ?? '').($contact['phone'] ?? ''))));
        if ($waId === '') {
            return null;
        }
        if ($byWa = DB::table('contacts')->where('business_id', $businessId)->where('wa_id', $waId)->value('id')) {
            return $byWa;
        }
        $id = $contactId && ! DB::table('contacts')->where('id', $contactId)->exists() ? $contactId : (string) Str::uuid();
        $contact['id'] = $id;
        $contact['wa_id'] = $waId;
        $contact['phone'] = $contact['phone'] ?? $waId;
        $contact['name'] = $contact['name'] ?? 'Unknown Contact';
        if (! empty($contact['created_by']) && ! DB::table('users')->where('id', $contact['created_by'])->exists()) {
            $contact['created_by'] = null;
        }
        DB::table('contacts')->insert($this->row('contacts', $contact, $businessId));

        return $id;
    }

    private function ensureMedia(?array $media, ?string $mediaId, string $businessId): ?string
    {
        if (! $mediaId) {
            return null;
        }
        $owner = DB::table('media_uploads')->where('id', $mediaId)->value('business_id');
        if ($owner) {
            return $owner === $businessId ? $mediaId : null;
        }
        if (! $media || empty($media['path'])) {
            return null;
        }
        if (! empty($media['uploaded_by']) && ! DB::table('users')->where('id', $media['uploaded_by'])->exists()) {
            $media['uploaded_by'] = null;
        }
        DB::table('media_uploads')->insert($this->row('media_uploads', $media, $businessId));

        return $mediaId;
    }
}
