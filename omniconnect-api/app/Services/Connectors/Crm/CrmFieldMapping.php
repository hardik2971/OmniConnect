<?php

namespace App\Services\Connectors\Crm;

use App\Models\AttributeKey;
use App\Models\ConnectedAccount;
use App\Models\Contact;
use App\Models\HubspotConnection;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\HubspotService;
use App\Services\Connectors\OAuthAccountService;
use App\Services\Connectors\PhoneNumber;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Which contact field goes to which CRM field, per connected CRM. A mapping is a list of {source, target}: source is one
 * of our fields (SOURCES, or "attribute:<name>" for a custom contact attribute), target the CRM's own field name.
 * Nothing stored means the built-in matching (DEFAULTS), which is exactly what was sent before mappings existed.
 */
class CrmFieldMapping
{
    public const HUBSPOT = 'hubspot';

    public const PROVIDERS = [self::HUBSPOT => 'HubSpot', OAuthAccountService::SALESFORCE => 'Salesforce', OAuthAccountService::ZOHO => 'Zoho CRM'];

    public const SOURCES = [
        'name' => 'Full name', 'first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'phone' => 'Phone number',
        'company' => 'Company', 'lifecycle_stage' => 'Lifecycle stage', 'tags' => 'Tags', 'source' => 'Source',
    ];

    public const ATTRIBUTE = 'attribute:';

    public const DEFAULTS = [
        self::HUBSPOT => [['source' => 'first_name', 'target' => 'firstname'], ['source' => 'last_name', 'target' => 'lastname'], ['source' => 'phone', 'target' => 'phone']],
        OAuthAccountService::SALESFORCE => [['source' => 'first_name', 'target' => 'FirstName'], ['source' => 'last_name', 'target' => 'LastName'],
            ['source' => 'phone', 'target' => 'MobilePhone'], ['source' => 'email', 'target' => 'Email']],
        OAuthAccountService::ZOHO => [['source' => 'first_name', 'target' => 'First_Name'], ['source' => 'last_name', 'target' => 'Last_Name'],
            ['source' => 'phone', 'target' => 'Mobile'], ['source' => 'email', 'target' => 'Email']],
    ];

    /** HubSpot contacts are matched by phone; Salesforce and Zoho by phone or e-mail, so one of them must be sent. */
    public const IDENTITY = [self::HUBSPOT => ['phone'], OAuthAccountService::SALESFORCE => ['phone', 'email'], OAuthAccountService::ZOHO => ['phone', 'email']];

    /** Contact columns only a custom mapping sends: changing one of them sends the contact again. */
    public const EXTRA_CONTACT_COLUMNS = ['email', 'company', 'lifecycle_stage', 'source', 'attributes'];

    private const MAX_ROWS = 50;

    public function __construct(private OAuthAccountService $accounts, private HubspotService $hubspot) {}

    // ── Stored mapping ──────────────────────────────────────────────────────

    /** The saved mapping of the current workspace, or null for the built-in one. */
    public function stored(string $provider): ?array
    {
        $map = $provider === self::HUBSPOT
            ? HubspotConnection::query()->value('field_map')
            : ($this->accounts->account($provider)?->settings['field_map'] ?? null);
        if (is_string($map)) {
            $map = json_decode($map, true);
        }

        return is_array($map) && $map !== [] ? $map : null;
    }

    public static function current(string $provider, ?array $stored): array
    {
        return $stored ?? self::DEFAULTS[$provider];
    }

    /** Our fields an administrator can choose from: the built-in ones and the workspace's custom attributes. */
    public function sources(): array
    {
        $out = [];
        foreach (self::SOURCES as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label, 'custom' => false];
        }
        foreach (AttributeKey::query()->orderBy('name')->pluck('name') as $name) {
            $out[] = ['key' => self::ATTRIBUTE.$name, 'label' => $name, 'custom' => true];
        }

        return $out;
    }

    /**
     * Checks a mapping against the CRM's live field list and stores it; null (or the built-in list itself) goes back to the
     * built-in matching.
     *
     * @return array|null the stored mapping
     */
    public function save(string $provider, ?array $rows): ?array
    {
        $account = $provider === self::HUBSPOT ? null : $this->accounts->accountOrFail($provider);
        $connection = $provider === self::HUBSPOT
            ? (HubspotConnection::query()->first() ?? throw new ConnectorException('HubSpot is not connected.', 409))
            : null;

        $map = $rows === null ? null : $this->validated($provider, $rows);
        if ($map !== null && $map === self::DEFAULTS[$provider]) {
            $map = null;
        }
        if ($connection) {
            $connection->update(['field_map' => $map]);
        } else {
            $settings = $account->settings ?? [];
            unset($settings['field_map']);
            $account->update(['settings' => $settings + ($map ? ['field_map' => $map] : [])]);
        }

        return $map;
    }

    private function validated(string $provider, array $rows): array
    {
        $fail = fn (string $key, string $message) => throw ValidationException::withMessages([$key => $message]);
        if (count($rows) > self::MAX_ROWS) {
            $fail('mapping', 'Map at most '.self::MAX_ROWS.' fields.');
        }
        $sources = array_column($this->sources(), 'key');
        $fields = collect($this->fields($provider))->keyBy('name');
        $map = [];
        $targets = [];
        foreach (array_values($rows) as $i => $row) {
            $source = is_array($row) ? (string) ($row['source'] ?? '') : '';
            $target = is_array($row) ? (string) ($row['target'] ?? '') : '';
            if (! in_array($source, $sources, true)) {
                $fail("mapping.$i.source", 'Choose one of the contact fields.');
            }
            if (! $fields->has($target)) {
                $fail("mapping.$i.target", "\"$target\" is not a field ".self::PROVIDERS[$provider].' lets us fill in.');
            }
            if (isset($targets[$target])) {
                $fail("mapping.$i.target", $fields[$target]['label'].' is chosen twice.');
            }
            $targets[$target] = true;
            $map[] = ['source' => $source, 'target' => $target];
        }
        $mapped = array_column($map, 'source');
        if (! array_intersect(self::IDENTITY[$provider], $mapped)) {
            $fail('mapping', $provider === self::HUBSPOT
                ? 'Keep the phone number mapped: HubSpot contacts are matched by it.'
                : 'Keep the phone number or the email mapped: contacts are matched by them.');
        }
        foreach ($fields->where('required', true) as $name => $field) {
            if (! isset($targets[$name])) {
                $fail('mapping', self::PROVIDERS[$provider].' needs '.$field['label'].' on every contact. Map a field to it.');
            }
        }

        return $map;
    }

    // ── The CRM's fields ────────────────────────────────────────────────────

    /**
     * The fields we can write, read live from the CRM.
     *
     * @return array<int, array{name: string, label: string, type: string, required: bool}>
     */
    public function fields(string $provider): array
    {
        $rows = match ($provider) {
            self::HUBSPOT => $this->hubspotFields(),
            OAuthAccountService::SALESFORCE => $this->salesforceFields($this->accounts->accountOrFail($provider)),
            OAuthAccountService::ZOHO => $this->zohoFields($this->accounts->accountOrFail($provider)),
        };
        usort($rows, fn ($a, $b) => strcasecmp($a['label'], $b['label']));

        return $rows;
    }

    private function hubspotFields(): array
    {
        $res = Http::withToken($this->hubspot->accessToken(Tenant::idOrFail()))->acceptJson()->timeout(20)->get('https://api.hubapi.com/crm/v3/properties/contacts');
        if (in_array($res->status(), [401, 403], true)) {
            throw new ReconnectRequired('HubSpot did not let us read its contact fields. Connect HubSpot again to allow it.');
        }
        if (! $res->successful()) {
            throw new ConnectorException('HubSpot fields could not be read ('.$res->status().').', 502);
        }
        $types = ['string', 'number', 'enumeration', 'date', 'phone_number'];

        return collect($res->json('results') ?? [])
            ->filter(fn ($p) => in_array($p['type'] ?? '', $types, true) && empty($p['hidden']) && empty($p['calculated'])
                && empty($p['modificationMetadata']['readOnlyValue']))
            ->map(fn ($p) => ['name' => (string) $p['name'], 'label' => (string) ($p['label'] ?? $p['name']), 'type' => (string) $p['type'], 'required' => false])
            ->values()->all();
    }

    private function salesforceFields(ConnectedAccount $a): array
    {
        $res = $this->accounts->request($a, 'GET', $a->base_url.'/services/data/'.SalesforceClient::VERSION.'/sobjects/Contact/describe');
        if (in_array($res->status(), [401, 403], true)) {
            throw new ReconnectRequired('Salesforce did not let us read its contact fields. Connect Salesforce again to allow it.');
        }
        if (! $res->successful()) {
            throw new ConnectorException('Salesforce fields could not be read ('.$res->status().').', 502);
        }
        $types = ['string', 'email', 'phone', 'picklist', 'multipicklist', 'textarea', 'url', 'double', 'int', 'currency', 'percent', 'date'];

        return collect($res->json('fields') ?? [])
            ->filter(fn ($f) => in_array($f['type'] ?? '', $types, true) && ! empty($f['createable']) && ! empty($f['updateable']) && empty($f['calculated']))
            ->map(fn ($f) => ['name' => (string) $f['name'], 'label' => (string) ($f['label'] ?? $f['name']), 'type' => (string) $f['type'],
                'required' => empty($f['nillable']) && empty($f['defaultedOnCreate'])])
            ->values()->all();
    }

    private function zohoFields(ConnectedAccount $a): array
    {
        $res = $this->accounts->request($a, 'GET', $a->base_url.'/crm/v6/settings/fields', ['query' => ['module' => 'Contacts']]);
        if (in_array($res->status(), [401, 403], true)) {
            // Accounts connected before field mapping existed lack ZohoCRM.settings.fields.READ (OAUTH_SCOPE_MISMATCH).
            throw new ReconnectRequired('Zoho CRM did not let us read its contact fields. Connect Zoho CRM again to allow it.');
        }
        if (! $res->successful()) {
            throw new ConnectorException('Zoho CRM fields could not be read ('.$res->status().').', 502);
        }
        $types = ['text', 'email', 'phone', 'picklist', 'multiselectpicklist', 'textarea', 'website', 'integer', 'bigint', 'double', 'currency', 'date'];

        return collect($res->json('fields') ?? [])
            ->filter(fn ($f) => in_array($f['data_type'] ?? '', $types, true) && empty($f['read_only']) && empty($f['field_read_only']))
            ->map(fn ($f) => ['name' => (string) $f['api_name'], 'label' => (string) ($f['field_label'] ?? $f['api_name']), 'type' => (string) $f['data_type'],
                'required' => ! empty($f['system_mandatory'])])
            ->values()->all();
    }

    // ── Applying a mapping ──────────────────────────────────────────────────

    /**
     * Our value of each mapped field for this contact. HubSpot splits a name at its first space and gets the number from
     * $e164; Salesforce and Zoho keep the last word as the (required) last name.
     */
    public static function values(string $provider, Contact $c, array $map, ?string $e164 = null): array
    {
        $hubspot = $provider === self::HUBSPOT;
        $name = $hubspot ? trim((string) $c->name) : (string) ($c->name ?: $c->label());
        if ($hubspot) {
            $space = strpos($name, ' ');
            [$first, $last] = $space === false ? [$name, ''] : [substr($name, 0, $space), trim(substr($name, $space + 1))];
        } else {
            [$first, $last] = CrmClient::names($name);
        }
        $out = [];
        foreach (array_unique(array_column($map, 'source')) as $source) {
            $out[$source] = match ($source) {
                'name' => $name,
                'first_name' => $first,
                'last_name' => $last,
                'phone' => $hubspot ? $e164 : $c->plusNumber(),
                'email', 'company', 'lifecycle_stage', 'source' => $c->{$source},
                'tags' => $c->tags()->orderBy('name')->pluck('name')->implode(', ') ?: null,
                default => self::text($c->attributes[substr($source, strlen(self::ATTRIBUTE))] ?? null),
            };
        }

        return $out;
    }

    /** The CRM record for a contact. HubSpot gets every mapped field (empty clears it); Salesforce and Zoho only filled ones. */
    public static function record(string $provider, Contact $c, array $map, ?string $e164 = null): array
    {
        $values = self::values($provider, $c, $map, $e164);
        $record = [];
        foreach ($map as $row) {
            $value = $values[$row['source']] ?? null;
            $value = $value === null ? '' : (string) $value;
            if ($provider === self::HUBSPOT || $value !== '') {
                $record[$row['target']] = $value;
            }
        }

        return $record;
    }

    /** The loop guard of a custom mapping: the same fields, sent or read back, give the same fingerprint. */
    public static function fingerprint(array $record): string
    {
        $norm = array_map(fn ($v) => trim(self::text($v) ?? ''), $record);
        ksort($norm);

        return hash('sha256', json_encode($norm));
    }

    /** HubSpot properties to ask for with a custom mapping. */
    public static function targets(array $map): array
    {
        return array_values(array_unique(array_column($map, 'target')));
    }

    /** The first HubSpot property our phone number goes to — the one contacts are matched by. */
    public static function phoneTarget(?array $map): string
    {
        foreach ($map ?? [] as $row) {
            if ($row['source'] === 'phone') {
                return $row['target'];
            }
        }

        return 'phone';
    }

    /**
     * A HubSpot contact read through a custom mapping: name and number like the built-in reading, plus the other fields
     * that can be brought in (e-mail, company, lifecycle stage, custom attributes). Tags and source stay ours.
     *
     * @return array{name: string, country_code: string, phone: string, extra: array}|null null without a usable phone
     */
    public static function fromHubspot(array $props, array $map): ?array
    {
        $get = fn (string $source) => collect($map)->where('source', $source)->map(fn ($r) => trim((string) ($props[$r['target']] ?? '')))->first(fn ($v) => $v !== '');
        $raw = (string) $get('phone');
        if ($raw === '') {
            return null;
        }
        [$cc, $national] = PhoneNumber::split(PhoneNumber::digits($raw));
        if ($national === '' || strlen($national) < 6) {
            return null;
        }
        $name = $get('name') ?? trim(implode(' ', array_filter([$get('first_name'), $get('last_name')])));
        $extra = [];
        if (($email = $get('email')) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $extra['email'] = mb_substr($email, 0, 255);
        }
        if ($company = $get('company')) {
            $extra['company'] = mb_substr($company, 0, 255);
        }
        if (($stage = strtolower((string) $get('lifecycle_stage'))) && in_array($stage, Contact::LIFECYCLE_STAGES, true)) {
            $extra['lifecycle_stage'] = $stage;
        }
        foreach ($map as $row) {
            if (str_starts_with($row['source'], self::ATTRIBUTE) && ($v = $get($row['source'])) !== null) {
                $extra['attributes'][substr($row['source'], strlen(self::ATTRIBUTE))] = $v;
            }
        }

        return ['name' => $name !== '' ? $name : '+'.$cc.$national, 'country_code' => $cc, 'phone' => $national, 'extra' => $extra];
    }

    /** The fingerprint of what HubSpot holds in the mapped properties (compare with fingerprint(record(...))). */
    public static function hubspotFingerprint(array $props, array $map): string
    {
        $record = [];
        foreach (self::targets($map) as $target) {
            $record[$target] = $props[$target] ?? '';
        }

        return self::fingerprint($record);
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }

        return is_array($v) ? implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : json_encode($x), $v)) : (string) $v;
    }
}
