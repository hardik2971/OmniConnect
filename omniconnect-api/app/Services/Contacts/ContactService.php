<?php

namespace App\Services\Contacts;

use App\Events\Domain\ContactCreated;
use App\Models\AttributeKey;
use App\Models\AutomationRule;
use App\Models\Contact;
use App\Models\ContactSource;
use App\Models\Conversation;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\User;
use App\Services\Inbox\ConversationService;
use App\Services\Rules\RuleEngine;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Contacts: phone normalisation (country_code + national → wa_id), attributes, tags, sources,
 * CSV-style import (validate + upsert), export and the inbound find-or-create used by the webhook.
 */
class ContactService
{
    public const MAX_ATTRIBUTE_KEYS = 50;

    public const SYSTEM_SOURCES = ['App', 'WhatsApp', 'Import', 'Shopify', 'HubSpot'];

    public const IMPORT_MAX_ROWS = 10000;

    // ── Reads ────────────────────────────────────────────────────────────────

    public function query(array $f): Builder
    {
        $q = Contact::query()->with('tags:tags.id,tags.name');
        if (($search = trim((string) ($f['search'] ?? ''))) !== '') {
            $digits = Phone::digits($search);
            $q->where(function (Builder $w) use ($search, $digits) {
                $w->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")->orWhere('company', 'like', "%{$search}%");
                if ($digits !== '') {
                    $w->orWhere('wa_id', 'like', "%{$digits}%");
                }
            });
        }
        if (! empty($f['tag'])) {
            $tags = (array) $f['tag'];
            $q->whereHas('tags', fn ($t) => $t->whereIn('tags.name', $tags)->orWhereIn('tags.id', $tags));
        }
        if (! empty($f['source'])) {
            $q->where('source', $f['source']);
        }
        if (! empty($f['lifecycle_stage'])) {
            $q->where('lifecycle_stage', $f['lifecycle_stage']);
        }
        if (isset($f['allow_campaign']) && $f['allow_campaign'] !== '') {
            $q->where('allow_campaign', filter_var($f['allow_campaign'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($f['email_opted_out']) && $f['email_opted_out'] !== '') {
            $q->where('email_opted_out', filter_var($f['email_opted_out'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($f['is_blocked']) && $f['is_blocked'] !== '') {
            $q->where('is_blocked', filter_var($f['is_blocked'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($f['segment_id'])) {
            $segment = Segment::findOrFail($f['segment_id']);
            app(SegmentService::class)->applySegment($q, $segment);
        }
        if (! empty($f['ids'])) {
            $q->whereIn('id', (array) $f['ids']);
        }
        if (! empty($f['created_from'])) {
            $q->where('created_at', '>=', $f['created_from']);
        }
        if (! empty($f['created_to'])) {
            $q->where('created_at', '<=', $f['created_to']);
        }

        return $q;
    }

    public function format(Contact $c, bool $mask = false): array
    {
        $attributes = $c->getAttribute('attributes') ?? [];

        return [
            'id' => $c->id,
            'name' => $c->name,
            'country_code' => $c->country_code,
            'contact_no' => $mask ? Phone::mask($c->phone) : $c->phone,
            'phone' => $c->plusNumber($mask),
            'wa_id' => $mask ? Phone::mask($c->wa_id) : $c->wa_id,
            'email' => $c->email,
            'company' => $c->company,
            'lifecycle_stage' => $c->lifecycle_stage ?? 'lead',
            'is_muted' => $c->muted_at !== null,
            'source' => $c->source,
            'allow_campaign' => (bool) $c->allow_campaign,
            'email_opted_out' => (bool) $c->email_opted_out,
            'is_blocked' => (bool) $c->is_blocked,
            'tags' => $c->relationLoaded('tags') ? $c->tags->pluck('name')->values()->all() : $c->tags()->pluck('name')->all(),
            'attributes' => collect($attributes)->map(fn ($v, $k) => ['key' => (string) $k, 'value' => is_scalar($v) ? (string) $v : json_encode($v)])->values()->all(),
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'created_by' => $c->created_by,
            'created_at' => $c->created_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    // ── Writes ───────────────────────────────────────────────────────────────

    /** @param  array  $data  name, country_code, contact_no|phone, email, source, allow_campaign, tags[], attributes */
    public function create(array $data, ?User $actor): Contact
    {
        $phone = $this->parsePhone($data);
        if (Contact::where('wa_id', $phone['wa_id'])->exists()) {
            throw ValidationException::withMessages(['contact_no' => 'A contact with this number already exists.']);
        }

        $contact = DB::transaction(function () use ($data, $phone, $actor) {
            $contact = Contact::create([
                'name' => $this->cleanName($data['name'] ?? null) ?? '+'.$phone['wa_id'],
                'country_code' => $phone['country_code'],
                'phone' => $phone['phone'],
                'wa_id' => $phone['wa_id'],
                'email' => $data['email'] ?? null,
                'company' => $data['company'] ?? null,
                'lifecycle_stage' => $data['lifecycle_stage'] ?? 'lead',
                'source' => $this->ensureSource($data['source'] ?? 'App'),
                'allow_campaign' => array_key_exists('allow_campaign', $data) ? (bool) $data['allow_campaign'] : true,
                'email_opted_out' => ! empty($data['email_opted_out']),
                'email_opted_out_at' => ! empty($data['email_opted_out']) ? now() : null,
                'attributes' => $this->normaliseAttributes($data['attributes'] ?? null) ?: null,
                'created_by' => $actor?->id,
            ]);
            if (! empty($data['tags'])) {
                $this->syncTags($contact, (array) $data['tags'], $actor);
            }

            return $contact;
        });

        ContactCreated::dispatch($contact);

        return $contact;
    }

    public function update(Contact $contact, array $data, ?User $actor): Contact
    {
        $updates = [];
        $numberChanged = false;
        if (array_key_exists('contact_no', $data) || array_key_exists('phone', $data) || array_key_exists('country_code', $data)) {
            $phone = $this->numberUpdate($contact, $data, $actor);
            if ($phone) {
                $updates += $phone;
                $numberChanged = $phone['wa_id'] !== $contact->wa_id;
            }
        }
        if (array_key_exists('name', $data)) {
            $updates['name'] = $this->cleanName($data['name']) ?? $contact->name;
        }
        foreach (['email', 'company', 'lifecycle_stage', 'allow_campaign'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('is_muted', $data)) {
            $updates['muted_at'] = $data['is_muted'] ? ($contact->muted_at ?? now()) : null;
        }
        if (array_key_exists('source', $data)) {
            $updates['source'] = $data['source'] ? $this->ensureSource($data['source']) : null;
        }
        if (array_key_exists('attributes', $data)) {
            $updates['attributes'] = $this->normaliseAttributes($data['attributes']) ?: null;
        }

        $beforeAttributes = $contact->getAttribute('attributes') ?? [];

        if (array_key_exists('email_opted_out', $data)) {
            $optedOut = (bool) $data['email_opted_out'];
            $updates['email_opted_out'] = $optedOut;
            $updates['email_opted_out_at'] = $optedOut ? ($contact->email_opted_out_at ?? now()) : null;
        }

        DB::transaction(function () use ($contact, $updates, $data, $actor, $numberChanged) {
            $contact->update($updates);
            if ($numberChanged) {
                // The new number has not written to us: its 24-hour WhatsApp window is not open.
                Conversation::query()->where('contact_id', $contact->id)
                    ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', Conversation::WHATSAPP))
                    ->where('window_expires_at', '>', now())->update(['window_expires_at' => now()]);
            }
            if (array_key_exists('tags', $data)) {
                $this->syncTags($contact, (array) $data['tags'], $actor);
            }
        });

        if (array_key_exists('attributes', $updates)) {
            $this->fireAttributeRules($contact, $beforeAttributes, $updates['attributes'] ?? []);
        }

        return $contact->refresh();
    }

    /**
     * Webhook path: the contact for a WhatsApp sender, created with the profile name when new.
     *
     * @return array{0: Contact, 1: bool} [contact, created]
     */
    public function findOrCreateInbound(string $businessId, string $waId, ?string $profileName): array
    {
        return Tenant::run($businessId, function () use ($businessId, $waId, $profileName) {
            $waId = Phone::digits($waId);
            $contact = Contact::where('wa_id', $waId)->first();
            if ($contact) {
                if ($profileName && (! $contact->name || $contact->name === '+'.$waId)) {
                    $contact->update(['name' => $this->cleanName($profileName)]);
                }

                return [$contact, false];
            }
            [$cc, $national] = Phone::split($waId);
            $contact = Contact::create([
                'business_id' => $businessId,
                'name' => $this->cleanName($profileName) ?? '+'.$waId,
                'country_code' => $cc ?: null,
                'phone' => $national,
                'wa_id' => $waId,
                'source' => $this->ensureSource('WhatsApp'),
                'allow_campaign' => true,
            ]);
            ContactCreated::dispatch($contact);

            return [$contact, true];
        });
    }

    public function syncTags(Contact $contact, array $names, ?User $actor): void
    {
        $ids = collect($names)->map(fn ($n) => trim((string) (is_array($n) ? ($n['name'] ?? '') : $n)))->filter()->unique()
            ->map(fn ($name) => Tag::where('name', $name)->orWhere('id', $name)->value('id')
                ?? Tag::create(['name' => mb_substr($name, 0, 100), 'created_by' => $actor?->id])->id)
            ->all();
        $contact->tags()->sync($ids);
        $contact->unsetRelation('tags');
    }

    /** Creates a contact source on first use (sources are case-insensitively unique). */
    public function ensureSource(?string $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $normalized = self::normalizeSource($name);
        $source = ContactSource::where('normalized_name', $normalized)->first()
            ?? ContactSource::create(['name' => mb_substr($name, 0, 100), 'normalized_name' => $normalized, 'is_system' => in_array($normalized, array_map([self::class, 'normalizeSource'], self::SYSTEM_SOURCES), true)]);

        return $source->name;
    }

    public static function normalizeSource(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));
    }

    /** Seeds the built-in sources for the active business (idempotent). */
    public function ensureSystemSources(): void
    {
        foreach (self::SYSTEM_SOURCES as $name) {
            ContactSource::firstOrCreate(['normalized_name' => self::normalizeSource($name)], ['name' => $name, 'is_system' => true]);
        }
    }

    /**
     * Accepts [{key,value}] or {key: value}. Unknown keys are registered as attribute keys
     * (up to MAX_ATTRIBUTE_KEYS per business).
     */
    public function normaliseAttributes(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $pairs = [];
        foreach ($input as $k => $v) {
            if (is_array($v) && array_key_exists('key', $v)) {
                $key = trim((string) $v['key']);
                $value = $v['value'] ?? null;
            } else {
                $key = trim((string) $k);
                $value = $v;
            }
            if ($key === '' || $value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $pairs[mb_substr($key, 0, 100)] = is_scalar($value) ? mb_substr(trim((string) $value), 0, 1000) : $value;
        }
        if ($pairs) {
            $this->ensureAttributeKeys(array_keys($pairs));
        }

        return $pairs;
    }

    public function ensureAttributeKeys(array $names): void
    {
        $existing = AttributeKey::whereIn('name', $names)->pluck('name')->all();
        $missing = array_values(array_diff($names, $existing));
        if (! $missing) {
            return;
        }
        if (AttributeKey::count() + count($missing) > self::MAX_ATTRIBUTE_KEYS) {
            throw ValidationException::withMessages(['attributes' => 'ATTRIBUTE_LIMIT_REACHED: a business can have at most '.self::MAX_ATTRIBUTE_KEYS.' attribute keys.']);
        }
        foreach ($missing as $name) {
            AttributeKey::create(['name' => $name, 'type' => 'text']);
        }
    }

    // ── Import / export ──────────────────────────────────────────────────────

    /** @return array{valid:int, invalid:int, duplicates:int, existing:int, errors: array} */
    public function validateImport(array $rows, ?string $defaultRegion): array
    {
        $seen = [];
        $errors = [];
        $valid = $invalid = $duplicates = 0;
        $parsed = [];
        foreach (array_values($rows) as $i => $row) {
            $row = $this->importRow($row);
            $phone = Phone::parse($row['contact_no'], $row['country_code'], $defaultRegion);
            if (! $phone['valid']) {
                $invalid++;
                $errors[] = ['row' => $i + 1, 'message' => 'Invalid phone number "'.$row['contact_no'].'".'];

                continue;
            }
            if (isset($seen[$phone['wa_id']])) {
                $duplicates++;
                $errors[] = ['row' => $i + 1, 'message' => 'Duplicate of row '.$seen[$phone['wa_id']].'.'];

                continue;
            }
            if ($row['email'] && ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                $invalid++;
                $errors[] = ['row' => $i + 1, 'message' => 'Invalid email "'.$row['email'].'".'];

                continue;
            }
            $seen[$phone['wa_id']] = $i + 1;
            $parsed[] = $phone['wa_id'];
            $valid++;
        }
        $existing = 0;
        foreach (array_chunk($parsed, 1000) as $chunk) {
            $existing += Contact::whereIn('wa_id', $chunk)->count();
        }

        return ['valid' => $valid, 'invalid' => $invalid, 'duplicates' => $duplicates, 'existing' => $existing, 'new' => $valid - $existing, 'errors' => array_slice($errors, 0, 500)];
    }

    /** @return array{created:int, updated:int, skipped:int, errors: array} */
    public function import(array $rows, array $tags, bool $updateExisting, ?string $defaultRegion, ?User $actor, ?string $source = null): array
    {
        $created = $updated = $skipped = 0;
        $errors = [];
        $seen = [];
        $source = $this->ensureSource($source ?: 'Import');
        $tagIds = collect($tags)->map(fn ($n) => trim((string) $n))->filter()->unique()
            ->map(fn ($name) => Tag::where('name', $name)->value('id') ?? Tag::create(['name' => mb_substr($name, 0, 100), 'created_by' => $actor?->id])->id)
            ->values()->all();
        $newContacts = [];

        foreach (array_values($rows) as $i => $raw) {
            $row = $this->importRow($raw);
            $phone = Phone::parse($row['contact_no'], $row['country_code'], $defaultRegion);
            if (! $phone['valid'] || isset($seen[$phone['wa_id']])) {
                $skipped++;
                $errors[] = ['row' => $i + 1, 'message' => $phone['valid'] ? 'Duplicate row.' : 'Invalid phone number.'];

                continue;
            }
            $seen[$phone['wa_id']] = true;
            try {
                $attributes = $this->normaliseAttributes($row['attributes']);
                $contact = Contact::where('wa_id', $phone['wa_id'])->first();
                if ($contact && ! $updateExisting) {
                    $skipped++;
                    if ($tagIds) {
                        $contact->tags()->syncWithoutDetaching($tagIds);
                    }

                    continue;
                }
                if ($contact) {
                    $contact->update(array_filter([
                        'name' => $this->cleanName($row['name']),
                        'email' => $row['email'] ?: null,
                        'company' => $row['company'],
                        'lifecycle_stage' => $row['lifecycle_stage'],
                        'allow_campaign' => $row['allow_campaign'],
                        'attributes' => $attributes ? array_merge($contact->getAttribute('attributes') ?? [], $attributes) : null,
                    ], fn ($v) => $v !== null));
                    $updated++;
                } else {
                    $contact = Contact::create([
                        'name' => $this->cleanName($row['name']) ?? '+'.$phone['wa_id'],
                        'country_code' => $phone['country_code'],
                        'phone' => $phone['phone'],
                        'wa_id' => $phone['wa_id'],
                        'email' => $row['email'] ?: null,
                        'company' => $row['company'],
                        'lifecycle_stage' => $row['lifecycle_stage'] ?? 'lead',
                        'source' => $row['source'] ? $this->ensureSource($row['source']) : $source,
                        'allow_campaign' => $row['allow_campaign'] ?? true,
                        'attributes' => $attributes ?: null,
                        'created_by' => $actor?->id,
                    ]);
                    $newContacts[] = $contact;
                    $created++;
                }
                $rowTags = array_filter(array_map('trim', is_array($row['tags']) ? $row['tags'] : explode(',', (string) $row['tags'])));
                $ids = $tagIds;
                foreach ($rowTags as $name) {
                    $ids[] = Tag::where('name', $name)->value('id') ?? Tag::create(['name' => mb_substr($name, 0, 100), 'created_by' => $actor?->id])->id;
                }
                if ($ids) {
                    $contact->tags()->syncWithoutDetaching(array_unique($ids));
                }
            } catch (ValidationException $e) {
                $skipped++;
                $errors[] = ['row' => $i + 1, 'message' => collect($e->errors())->flatten()->first()];
            }
        }

        foreach ($newContacts as $contact) {
            ContactCreated::dispatch($contact);
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => array_slice($errors, 0, 500)];
    }

    /** CSV export (UTF-8 with BOM so spreadsheet apps detect the encoding). */
    public function exportCsv(Builder $query, bool $mask = false): string
    {
        $keys = AttributeKey::orderBy('name')->pluck('name')->all();
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_merge(['Name', 'Country Code', 'Phone', 'WhatsApp Number', 'Email', 'Company', 'Lifecycle Stage', 'Source', 'Tags', 'Allow Campaign', 'Blocked', 'Created At'], $keys));
        $query->with('tags:tags.id,tags.name')->orderBy('created_at')->chunk(1000, function ($contacts) use ($out, $keys, $mask) {
            foreach ($contacts as $c) {
                $attrs = $c->getAttribute('attributes') ?? [];
                fputcsv($out, array_merge([
                    self::csvSafe($c->name),
                    $c->country_code,
                    $mask ? Phone::mask($c->phone) : $c->phone,
                    $c->plusNumber($mask),
                    self::csvSafe($c->email),
                    self::csvSafe($c->company),
                    ucfirst((string) $c->lifecycle_stage),
                    self::csvSafe($c->source),
                    self::csvSafe($c->tags->pluck('name')->implode(', ')),
                    $c->allow_campaign ? 'Yes' : 'No',
                    $c->is_blocked ? 'Yes' : 'No',
                    $c->created_at?->toIso8601String(),
                ], array_map(fn ($k) => self::csvSafe(is_scalar($attrs[$k] ?? null) ? (string) $attrs[$k] : ''), $keys)));
            }
        });
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Neutralises spreadsheet formula injection. */
    public static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * The phone columns for an edit, or null when the number stays the same. Refused: a number another contact of the
     * workspace has, a change by a member who only sees masked numbers, and (without confirm_number_change) a change for
     * a contact with WhatsApp or SMS chats: those chats are tied to the number, so new messages go to the new one while
     * the history stays in the same chat.
     */
    private function numberUpdate(Contact $contact, array $data, ?User $actor): ?array
    {
        $country = $data['country_code'] ?? $contact->country_code;
        $raw = $data['contact_no'] ?? $data['phone'] ?? $contact->phone;
        $same = Phone::digits((string) $raw) === Phone::digits((string) $contact->phone)
            && Phone::digits((string) $country) === Phone::digits((string) $contact->country_code);
        if ($same && $contact->wa_id) {
            return null;
        }
        if ($actor && app(ConversationService::class)->shouldMaskPhones($actor)) {
            throw ValidationException::withMessages(['contact_no' => 'Phone numbers are hidden for your role, so you can\'t change them. Ask an owner or administrator.']);
        }
        $phone = $this->parsePhone(['country_code' => $country, 'contact_no' => $raw]);
        if ($phone['wa_id'] === $contact->wa_id) {
            return ['country_code' => $phone['country_code'], 'phone' => $phone['phone']];
        }
        $taken = Contact::where('wa_id', $phone['wa_id'])->where('id', '!=', $contact->id)->first(['id', 'name']);
        if ($taken) {
            throw ValidationException::withMessages(['contact_no' => 'This number already belongs to another contact ('.$taken->label().'). Edit or delete that contact first.']);
        }
        $chats = $contact->wa_id !== null && Conversation::query()->where('contact_id', $contact->id)->whereNotNull('last_message_at')
            ->where(fn ($q) => $q->whereNull('channel')->orWhereIn('channel', [Conversation::WHATSAPP, Conversation::SMS]))->exists();
        if ($chats && empty($data['confirm_number_change'])) {
            throw ValidationException::withMessages(['confirm_number_change' => 'This contact has chats on +'.$contact->wa_id.'. New WhatsApp messages will go to the new number, '
                .'earlier messages stay in the same chat, and messages from the old number will start a new contact. Confirm to change it.']);
        }

        return ['country_code' => $phone['country_code'], 'phone' => $phone['phone'], 'wa_id' => $phone['wa_id']];
    }

    private function parsePhone(array $data): array
    {
        $raw = $data['contact_no'] ?? $data['phone'] ?? $data['wa_id'] ?? null;
        $phone = Phone::parse($raw, $data['country_code'] ?? null, $data['default_region'] ?? null);
        if (! $phone['valid']) {
            throw ValidationException::withMessages(['contact_no' => 'Enter a valid phone number with its country code.']);
        }

        return $phone;
    }

    private function cleanName(?string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name));

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    /** Maps a loose import row (front-end ContactBody or CSV header names) to canonical fields. */
    private function importRow(mixed $row): array
    {
        $row = is_array($row) ? $row : [];
        $lower = [];
        foreach ($row as $k => $v) {
            $lower[strtolower(str_replace([' ', '-'], '_', trim((string) $k)))] = $v;
        }
        $pick = function (array $keys) use ($lower) {
            foreach ($keys as $k) {
                if (isset($lower[$k]) && $lower[$k] !== '') {
                    return $lower[$k];
                }
            }

            return null;
        };

        $attributes = $lower['attributes'] ?? [];
        if (! is_array($attributes)) {
            $attributes = [];
        }
        $known = ['name', 'full_name', 'contact_name', 'country_code', 'countrycode', 'contact_no', 'phone', 'phone_number', 'mobile', 'number', 'whatsapp_number', 'wa_id',
            'email', 'email_address', 'company', 'company_name', 'lifecycle_stage', 'source', 'tags', 'tag', 'allow_campaign', 'attributes', 'id', 'created_at', 'blocked'];
        foreach ($lower as $k => $v) {
            if (! in_array($k, $known, true) && is_scalar($v) && trim((string) $v) !== '') {
                $attributes[$k] = (string) $v; // extra CSV columns become attributes
            }
        }

        $allow = $pick(['allow_campaign']);
        $stage = strtolower(trim((string) $pick(['lifecycle_stage'])));
        $company = trim((string) $pick(['company', 'company_name']));

        return [
            'name' => $pick(['name', 'full_name', 'contact_name']),
            'country_code' => $pick(['country_code', 'countrycode']),
            'contact_no' => (string) $pick(['contact_no', 'phone', 'phone_number', 'mobile', 'number', 'whatsapp_number', 'wa_id']),
            'email' => ($e = $pick(['email', 'email_address'])) ? trim((string) $e) : null,
            'company' => $company === '' ? null : mb_substr($company, 0, 255),
            'lifecycle_stage' => in_array($stage, Contact::LIFECYCLE_STAGES, true) ? $stage : null,
            'source' => $pick(['source']),
            'tags' => $pick(['tags', 'tag']) ?? [],
            'allow_campaign' => $allow === null ? null : filter_var($allow, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'attributes' => $attributes,
        ];
    }

    /** Fires attribute-added / attribute-changed automation rules for keys that changed. Never breaks the save. */
    private function fireAttributeRules(Contact $contact, array $before, array $after): void
    {
        $changed = [];
        foreach ($after as $name => $value) {
            if (! array_key_exists($name, $before) || $before[$name] === null || $before[$name] === '') {
                if ($value !== null && $value !== '') {
                    $changed[$name] = AutomationRule::TRIGGER_ATTRIBUTE_ADDED;
                }
            } elseif ((string) $before[$name] !== (string) $value) {
                $changed[$name] = AutomationRule::TRIGGER_ATTRIBUTE_CHANGED;
            }
        }
        if (! $changed) {
            return;
        }

        try {
            $keys = AttributeKey::whereIn('name', array_keys($changed))->pluck('id', 'name');
            foreach ($changed as $name => $trigger) {
                if ($keyId = $keys[$name] ?? null) {
                    app(RuleEngine::class)->runForAttributeTrigger($contact->business_id, $contact->id, $trigger, $keyId);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Attribute rules failed', ['contact_id' => $contact->id, 'error' => $e->getMessage()]);
        }
    }
}
