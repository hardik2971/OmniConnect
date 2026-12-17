<?php

namespace App\Services\Connectors\Crm;

use App\Jobs\Connectors\SyncCrmContact;
use App\Jobs\Connectors\SyncCrmContacts;
use App\Models\ConnectedAccount;
use App\Models\Contact;
use App\Models\CrmContactLink;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\DomainEvents;
use App\Services\Connectors\OAuthAccountService;
use App\Services\Contacts\ContactService;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Keeps contacts here and in Salesforce or Zoho CRM together. Importing adds people who are missing here and fills empty
 * e-mail addresses; it never changes a name. Exporting adds people who are missing there, and after that sends only what
 * was changed here.
 */
class CrmSyncService
{
    public const CLIENTS = [OAuthAccountService::SALESFORCE => SalesforceClient::class, OAuthAccountService::ZOHO => ZohoClient::class];

    private const STALLED_MINUTES = 10;

    /** Contacts saved by an import must not be sent straight back. */
    private static bool $importing = false;

    public static function client(string $provider): CrmClient
    {
        return app(self::CLIENTS[$provider]);
    }

    /** Called for every saved contact (see Contact::booted). */
    public static function contactSaved(Contact $c): void
    {
        $base = ['name', 'email', 'wa_id'];
        if (self::$importing || ! ($c->wasRecentlyCreated || $c->wasChanged([...$base, ...CrmFieldMapping::EXTRA_CONTACT_COLUMNS])) || ! ($c->wa_id || $c->email)) {
            return;
        }
        $accounts = ConnectedAccount::withoutGlobalScopes()->where('business_id', $c->business_id)->whereIn('provider', array_keys(self::CLIENTS))->get(['provider', 'settings']);
        foreach ($accounts as $a) {
            // Other fields only matter to an account whose own mapping sends them.
            if ($c->wasRecentlyCreated || $c->wasChanged($base) || ! empty($a->settings['field_map'])) {
                SyncCrmContact::dispatch($c->business_id, $a->provider, $c->id)->afterCommit();
            }
        }
    }

    public function start(ConnectedAccount $a): void
    {
        $sync = $a->settings['sync'] ?? [];
        if (($sync['status'] ?? '') === 'running' && ($sync['progress_at'] ?? 0) > now()->subMinutes(self::STALLED_MINUTES)->timestamp) {
            throw new ConnectorException('A sync is already running.', 409);
        }
        $run = now()->getTimestampMs();
        $this->report($a, ['status' => 'running', 'run' => $run, 'error' => null, 'imported' => 0, 'exported' => 0, 'skipped' => 0, 'failed' => 0]);
        SyncCrmContacts::dispatch($a->business_id, $a->provider, $run);
    }

    public function report(ConnectedAccount $a, array $values): void
    {
        $settings = $a->settings ?? [];
        $settings['sync'] = array_merge($settings['sync'] ?? [], $values, ['progress_at' => now()->timestamp]);
        $a->update(['settings' => $settings]);
    }

    /** @return string imported | skipped */
    public function import(ConnectedAccount $a, array $row): string
    {
        $link = CrmContactLink::where('provider', $a->provider)->where('external_id', $row['id'])->first();
        $phone = $this->phone($row['phone'] ?? null, $a->settings['country_code'] ?? null);
        $contact = $link ? Contact::find($link->contact_id) : ($phone ? Contact::where('wa_id', $phone['wa_id'])->first() : null);
        $email = filter_var($row['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: null;
        if (! $contact && ! $phone) {
            return 'skipped'; // someone without a full number can't be messaged
        }
        self::$importing = true;
        try {
            $result = 'skipped';
            if (! $contact) {
                $contact = Contact::create([
                    'name' => mb_substr(trim($row['name']), 0, 255) ?: '+'.$phone['wa_id'], 'country_code' => $phone['country_code'], 'phone' => $phone['phone'], 'wa_id' => $phone['wa_id'],
                    'email' => $email, 'source' => app(ContactService::class)->ensureSource(OAuthAccountService::PROVIDERS[$a->provider]['label']),
                ]);
                DomainEvents::contactCreated($contact);
                $result = 'imported';
            } elseif (! $contact->email && $email) {
                $contact->update(['email' => $email]);
                $result = 'imported';
            }
            if (! $link) {
                $this->link($a, $contact, $row['id'], $this->hash($a, $contact));
            }

            return $result;
        } finally {
            self::$importing = false;
        }
    }

    /** @return string exported | skipped */
    public function export(ConnectedAccount $a, Contact $c): string
    {
        if (! $c->wa_id && ! $c->email) {
            return 'skipped';
        }
        $client = self::client($a->provider);
        $fields = CrmFieldMapping::record($a->provider, $c, CrmFieldMapping::current($a->provider, self::fieldMap($a)));
        $hash = $this->hash($a, $c, $fields);
        $link = CrmContactLink::where('provider', $a->provider)->where('contact_id', $c->id)->first();
        if ($link) {
            if ($link->synced_hash === $hash) {
                return 'skipped';
            }
            if ($client->update($a, $link->external_id, $fields)) {
                $link->update(['synced_hash' => $hash]);

                return 'exported';
            }
            $link->delete(); // removed over there: added again below
        } elseif ($found = $client->find($a, (string) $c->phone, $c->email)) {
            // Already known there: their record stays as it is until someone changes the contact here.
            $this->link($a, $c, $found, $hash);

            return 'skipped';
        }
        $this->link($a, $c, $client->create($a, $fields), $hash);

        return 'exported';
    }

    private function link(ConnectedAccount $a, Contact $c, string $externalId, string $hash): void
    {
        try {
            CrmContactLink::create(['provider' => $a->provider, 'contact_id' => $c->id, 'external_id' => $externalId, 'synced_hash' => $hash]);
        } catch (UniqueConstraintViolationException) {
            // Two records with one number: the first link stays.
        }
    }

    /** What was sent last. With the built-in mapping it stays the hash links were stored with before mappings existed. */
    private function hash(ConnectedAccount $a, Contact $c, ?array $record = null): string
    {
        $map = self::fieldMap($a);
        if (! $map) {
            return hash('sha256', json_encode([$c->name, $c->wa_id, $c->email]));
        }

        return CrmFieldMapping::fingerprint($record ?? CrmFieldMapping::record($a->provider, $c, $map));
    }

    private static function fieldMap(ConnectedAccount $a): ?array
    {
        $map = $a->settings['field_map'] ?? null;

        return is_array($map) && $map !== [] ? $map : null;
    }

    /** CRMs hold numbers as people typed them; without a country code the chosen one is used, or the row is left out. */
    private function phone(?string $raw, ?string $countryCode): ?array
    {
        $raw = trim((string) $raw);
        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        if ($raw === '' || ! $international && ! $countryCode) {
            return null;
        }
        $phone = Phone::parse($raw, $international ? null : $countryCode);

        return $phone['valid'] ? $phone : null;
    }
}
