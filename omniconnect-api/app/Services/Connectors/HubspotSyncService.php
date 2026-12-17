<?php

namespace App\Services\Connectors;

use App\Jobs\Connectors\SyncHubspotContact;
use App\Models\Contact;
use App\Models\HubspotConnection;
use App\Models\HubspotContactLink;
use App\Services\Connectors\Crm\CrmFieldMapping;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Two-way contact sync orchestration (HubSpot ⇄ OmniConnect). Loop guard: every write stores
 * fingerprint(fields) on the link row; a change whose fingerprint equals last_synced_hash is our
 * own echo and is skipped. All methods run inside Tenant::run($businessId).
 */
class HubspotSyncService
{
    public const CONTACT_SOURCE = 'HubSpot';

    /** Contacts changed by an import must not be sent straight back. */
    private static bool $importing = false;

    public function __construct(private HubspotContactService $hubspot, private HubspotService $oauth) {}

    /** Called for every saved contact (see Contact::booted). New contacts are sent by the SyncContactToHubspot listener. */
    public static function contactSaved(Contact $c): void
    {
        $base = ['name', 'country_code', 'phone', 'wa_id'];
        if (self::$importing || ! $c->wasChanged([...$base, ...CrmFieldMapping::EXTRA_CONTACT_COLUMNS])) {
            return;
        }
        $conn = HubspotConnection::withoutGlobalScope('business')->where('business_id', $c->business_id)->first(['id', 'field_map']);
        // Other fields only matter when the workspace's own mapping sends them.
        if (! $conn || (! $c->wasChanged($base) && empty($conn->field_map))) {
            return;
        }
        SyncHubspotContact::dispatch($c->business_id, $c->id)->afterCommit();
    }

    /** The workspace's custom field mapping, or null for the built-in name + phone matching. */
    private function fieldMap(): ?array
    {
        $map = HubspotConnection::query()->value('field_map');

        return is_array($map) && $map !== [] ? $map : null;
    }

    private static function properties(?array $map): array
    {
        return $map ? CrmFieldMapping::targets($map) : HubspotContactService::SYNCED_PROPERTIES;
    }

    /** Fields a custom mapping brings in besides name and number. Empty ones in HubSpot never clear ours. */
    private static function extra(?Contact $contact, array $extra): array
    {
        if (isset($extra['attributes'])) {
            $extra['attributes'] = array_merge($contact?->attributes ?? [], $extra['attributes']);
        }

        return $extra;
    }

    private static function tally(): array
    {
        return ['created' => 0, 'updated' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0];
    }

    private function recordLink(string $contactId, string $hubspotId, string $hash, string $direction): void
    {
        $values = ['hubspot_contact_id' => $hubspotId, 'last_synced_hash' => $hash, 'last_synced_at' => now(), 'last_direction' => $direction];
        $existing = HubspotContactLink::query()->where('contact_id', $contactId)->first();
        if ($existing) {
            $existing->update($values);

            return;
        }
        try {
            HubspotContactLink::create(['contact_id' => $contactId] + $values);
        } catch (UniqueConstraintViolationException $e) {
            // Another local contact already links this HubSpot contact (duplicate phone) — keep one link per side.
            Log::warning('[HubSpot sync] link conflict, skipping', ['contact_id' => $contactId, 'hubspot_id' => $hubspotId]);
        }
    }

    /** HubSpot → OmniConnect for one contact. @return string updated|linked|skipped */
    public function upsertFromHubspot(array $hsContact): string
    {
        $map = $this->fieldMap();
        $props = $hsContact['properties'] ?? [];
        $local = $map ? CrmFieldMapping::fromHubspot($props, $map) : HubspotContactService::fromHubspotProperties($props);
        if (! $local) {
            return 'skipped';
        }
        $hash = $map ? CrmFieldMapping::hubspotFingerprint($props, $map) : HubspotContactService::fingerprint($local);
        $extra = $local['extra'] ?? [];
        $hubspotId = (string) $hsContact['id'];

        $link = HubspotContactLink::query()->where('hubspot_contact_id', $hubspotId)->first();
        if ($link) {
            if ($link->last_synced_hash === $hash) {
                return 'skipped';
            }
            // Guard BEFORE the local write so the export side sees a matching fingerprint.
            $link->update(['last_synced_hash' => $hash, 'last_synced_at' => now(), 'last_direction' => 'import']);
            $contact = Contact::query()->find($link->contact_id);
            if ($contact) {
                $waId = $local['country_code'].$local['phone'];
                $clash = Contact::query()->where('wa_id', $waId)->whereKeyNot($contact->id)->exists();
                self::$importing = true;
                try {
                    $contact->update(['name' => $local['name']] + ($clash ? [] : [
                        'country_code' => $local['country_code'], 'phone' => $local['phone'], 'wa_id' => $waId,
                    ]) + self::extra($contact, $extra));
                } finally {
                    self::$importing = false;
                }
            }

            return 'updated';
        }

        $waId = $local['country_code'].$local['phone'];
        $contact = Contact::query()->where('wa_id', $waId)->first();
        if (! $contact) {
            $contact = Contact::create([
                'name' => $local['name'], 'country_code' => $local['country_code'], 'phone' => $local['phone'],
                'wa_id' => $waId, 'source' => self::CONTACT_SOURCE,
            ] + self::extra(null, $extra));
            DomainEvents::contactCreated($contact);
        }
        $this->recordLink($contact->id, $hubspotId, $hash, 'import');

        return 'linked';
    }

    /** OmniConnect → HubSpot for one contact. @return string created|updated|skipped */
    public function upsertToHubspot(Contact $contact): string
    {
        if (! HubspotContactService::hasSyncablePhone($contact->phone)) {
            return 'skipped';
        }
        $local = ['name' => (string) $contact->name, 'country_code' => (string) $contact->country_code, 'phone' => (string) $contact->phone];
        if ($local['country_code'] === '') {
            [$local['country_code'], $local['phone']] = PhoneNumber::split((string) $contact->wa_id);
        }
        $map = $this->fieldMap();
        $e164 = HubspotContactService::toE164($local['country_code'], $local['phone']);
        $props = $map ? CrmFieldMapping::record(CrmFieldMapping::HUBSPOT, $contact, $map, $e164) : HubspotContactService::toHubspotProperties($local);
        $hash = $map ? CrmFieldMapping::fingerprint($props) : HubspotContactService::fingerprint($local);
        $businessId = Tenant::idOrFail();

        $link = HubspotContactLink::query()->where('contact_id', $contact->id)->first();
        if ($link) {
            if ($link->last_synced_hash === $hash) {
                return 'skipped';
            }
            try {
                $this->hubspot->update($businessId, $link->hubspot_contact_id, $props);
                $link->update(['last_synced_hash' => $hash, 'last_synced_at' => now(), 'last_direction' => 'export']);

                return 'updated';
            } catch (ConnectorException $e) {
                Log::warning('[HubSpot sync] update failed, recreating', ['contact_id' => $contact->id, 'error' => $e->getMessage()]);
            }
        }

        $found = $this->hubspot->searchByPhone($businessId, $e164, CrmFieldMapping::phoneTarget($map), self::properties($map));
        if ($found) {
            $owned = HubspotContactLink::query()->where('hubspot_contact_id', (string) $found['id'])->first();
            if ($owned && $owned->contact_id !== $contact->id) {
                return 'skipped';
            }
            $this->hubspot->update($businessId, (string) $found['id'], $props);
            $this->recordLink($contact->id, (string) $found['id'], $hash, 'export');

            return 'updated';
        }
        $created = $this->hubspot->create($businessId, $props);
        $this->recordLink($contact->id, (string) $created['id'], $hash, 'export');

        return 'created';
    }

    /** Full two-way reconciliation ("Sync now"). Idempotent. */
    public function backfill(): array
    {
        $businessId = Tenant::idOrFail();
        $summary = ['imported' => self::tally(), 'exported' => self::tally()];
        $properties = self::properties($this->fieldMap());

        $after = null;
        do {
            $page = $this->hubspot->list($businessId, $after, $properties);
            foreach ($page['results'] as $hs) {
                try {
                    $summary['imported'][$this->upsertFromHubspot($hs)]++;
                } catch (\Throwable $e) {
                    $summary['imported']['failed']++;
                    Log::warning('[HubSpot sync] import failed', ['id' => $hs['id'] ?? null, 'error' => $e->getMessage()]);
                }
            }
            $after = $page['after'];
        } while ($after);

        Contact::query()->orderBy('created_at')->chunkById(100, function ($contacts) use (&$summary) {
            foreach ($contacts as $contact) {
                try {
                    $summary['exported'][$this->upsertToHubspot($contact)]++;
                } catch (\Throwable $e) {
                    $summary['exported']['failed']++;
                    Log::warning('[HubSpot sync] export failed', ['id' => $contact->id, 'error' => $e->getMessage()]);
                }
            }
        });

        return $summary;
    }

    /** Real-time export of one contact change (no-op when HubSpot is not connected). Never throws. */
    public function exportContact(string $contactId): void
    {
        try {
            if (! $this->oauth->isConnected(Tenant::idOrFail())) {
                return;
            }
            $contact = Contact::query()->find($contactId);
            if ($contact) {
                $this->upsertToHubspot($contact);
            }
        } catch (\Throwable $e) {
            Log::warning('[HubSpot sync] export trigger failed', ['contact_id' => $contactId, 'error' => $e->getMessage()]);
        }
    }

    /** Archive the HubSpot counterpart of a deleted local contact. Never throws. */
    public function archiveInHubspot(string $hubspotId): void
    {
        try {
            $businessId = Tenant::idOrFail();
            if ($this->oauth->isConnected($businessId)) {
                $this->hubspot->delete($businessId, $hubspotId);
            }
        } catch (\Throwable $e) {
            Log::warning('[HubSpot sync] archive failed', ['hubspot_id' => $hubspotId, 'error' => $e->getMessage()]);
        }
    }

    /** Webhook: pull one HubSpot contact in. */
    public function pullContact(string $hubspotId): void
    {
        $contact = $this->hubspot->get(Tenant::idOrFail(), $hubspotId, self::properties($this->fieldMap()));
        if ($contact) {
            $this->upsertFromHubspot($contact);
        }
    }

    /** Webhook: the HubSpot contact was deleted → delete the linked local contact. */
    public function deleteFromHubspot(string $hubspotId): void
    {
        $link = HubspotContactLink::query()->where('hubspot_contact_id', $hubspotId)->first();
        if (! $link) {
            return;
        }
        $contactId = $link->contact_id;
        $link->delete();
        Contact::query()->whereKey($contactId)->delete();
    }
}
