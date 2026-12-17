<?php

namespace App\Services\Connectors;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** HubSpot CRM Contacts client + the built-in OmniConnect ↔ HubSpot field matching (name + phone); see CrmFieldMapping for custom ones. */
class HubspotContactService
{
    public const SYNCED_PROPERTIES = ['firstname', 'lastname', 'phone'];

    public function __construct(private HubspotService $oauth) {}

    private function http(string $businessId): PendingRequest
    {
        return Http::withToken($this->oauth->accessToken($businessId))->acceptJson()->timeout(20);
    }

    private function json(Response $res, string $action): array
    {
        if (! $res->successful()) {
            throw new ConnectorException("HubSpot {$action} failed ({$res->status()}): ".($res->json('message') ?? 'unknown error'));
        }

        return $res->json() ?? [];
    }

    /** One page (100) of contacts + the next cursor. */
    public function list(string $businessId, ?string $after = null, array $properties = self::SYNCED_PROPERTIES): array
    {
        $query = ['limit' => 100, 'properties' => implode(',', $properties)];
        if ($after) {
            $query['after'] = $after;
        }
        $data = $this->json($this->http($businessId)->get(HubspotService::CONTACTS_URL, $query), 'list contacts');

        return ['results' => $data['results'] ?? [], 'after' => $data['paging']['next']['after'] ?? null];
    }

    /** $property: the HubSpot property our number goes to (see CrmFieldMapping::phoneTarget). */
    public function searchByPhone(string $businessId, string $e164, string $property = 'phone', array $properties = self::SYNCED_PROPERTIES): ?array
    {
        $data = $this->json($this->http($businessId)->post(HubspotService::CONTACTS_URL.'/search', [
            'filterGroups' => [['filters' => [['propertyName' => $property, 'operator' => 'EQ', 'value' => $e164]]]],
            'properties' => $properties,
            'limit' => 1,
        ]), 'search contacts');

        return $data['results'][0] ?? null;
    }

    public function get(string $businessId, string $hubspotId, array $properties = self::SYNCED_PROPERTIES): ?array
    {
        $res = $this->http($businessId)->get(HubspotService::CONTACTS_URL.'/'.$hubspotId, ['properties' => implode(',', $properties)]);
        if ($res->status() === 404) {
            return null;
        }

        return $this->json($res, 'get contact');
    }

    public function create(string $businessId, array $properties): array
    {
        return $this->json($this->http($businessId)->post(HubspotService::CONTACTS_URL, ['properties' => $properties]), 'create contact');
    }

    public function update(string $businessId, string $hubspotId, array $properties): array
    {
        return $this->json($this->http($businessId)->patch(HubspotService::CONTACTS_URL.'/'.$hubspotId, ['properties' => $properties]), 'update contact');
    }

    /** Archive (restorable for 90 days in HubSpot). */
    public function delete(string $businessId, string $hubspotId): void
    {
        $res = $this->http($businessId)->delete(HubspotService::CONTACTS_URL.'/'.$hubspotId);
        if (! $res->successful() && $res->status() !== 404) {
            throw new ConnectorException("HubSpot delete contact failed ({$res->status()}).");
        }
    }

    // ── Mapping ─────────────────────────────────────────────────────────────

    public static function toE164(string $countryCode, string $phone): string
    {
        return '+'.PhoneNumber::digits($countryCode.$phone);
    }

    public static function hasSyncablePhone(?string $phone): bool
    {
        return strlen(PhoneNumber::digits($phone)) >= 6;
    }

    /** @param  array{name: ?string, country_code: string, phone: string}  $c */
    public static function toHubspotProperties(array $c): array
    {
        $name = trim((string) ($c['name'] ?? ''));
        $space = strpos($name, ' ');

        return [
            'firstname' => $space === false ? $name : substr($name, 0, $space),
            'lastname' => $space === false ? '' : trim(substr($name, $space + 1)),
            'phone' => self::toE164($c['country_code'], $c['phone']),
        ];
    }

    /** @return array{name: string, country_code: string, phone: string}|null null without a usable phone */
    public static function fromHubspotProperties(array $props): ?array
    {
        $raw = trim((string) ($props['phone'] ?? ''));
        if ($raw === '') {
            return null;
        }
        [$cc, $national] = PhoneNumber::split(PhoneNumber::digits($raw));
        if ($national === '' || strlen($national) < 6) {
            return null;
        }
        $name = trim(implode(' ', array_filter([trim((string) ($props['firstname'] ?? '')), trim((string) ($props['lastname'] ?? ''))])));

        return ['name' => $name !== '' ? $name : '+'.$cc.$national, 'country_code' => $cc, 'phone' => $national];
    }

    /** Stable fingerprint (lower-cased name + E.164) — the loop guard for the two-way sync. */
    public static function fingerprint(array $c): string
    {
        return hash('sha256', mb_strtolower(trim((string) ($c['name'] ?? ''))).'|'.self::toE164($c['country_code'], $c['phone']));
    }
}
