<?php

namespace Tests\Feature\Growth\Connectors;

use App\Jobs\Connectors\SyncHubspotContact;
use App\Models\AttributeKey;
use App\Models\ConnectedAccount;
use App\Models\CrmContactLink;
use App\Models\HubspotConnection;
use App\Models\HubspotContactLink;
use App\Services\Connectors\HubspotSyncService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/** "Map & sync": an administrator chooses which contact field goes to which HubSpot, Salesforce or Zoho CRM field. */
class CrmFieldMappingTest extends GrowthTestCase
{
    private array $calls = [];

    /** @var callable */
    private $answer;

    private const HUBSPOT_PROPERTIES = ['results' => [
        ['name' => 'firstname', 'label' => 'First Name', 'type' => 'string'],
        ['name' => 'lastname', 'label' => 'Last Name', 'type' => 'string'],
        ['name' => 'phone', 'label' => 'Phone Number', 'type' => 'string'],
        ['name' => 'mobilephone', 'label' => 'Mobile Phone Number', 'type' => 'string'],
        ['name' => 'email', 'label' => 'Email', 'type' => 'string'],
        ['name' => 'lifecyclestage', 'label' => 'Lifecycle Stage', 'type' => 'enumeration'],
        ['name' => 'city', 'label' => 'City', 'type' => 'string'],
        ['name' => 'omni_tags', 'label' => 'WhatsApp tags', 'type' => 'string'],
        ['name' => 'hs_object_id', 'label' => 'Record ID', 'type' => 'number', 'modificationMetadata' => ['readOnlyValue' => true]],
        ['name' => 'num_notes', 'label' => 'Notes', 'type' => 'number', 'calculated' => true],
        ['name' => 'secret', 'label' => 'Hidden', 'type' => 'string', 'hidden' => true],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.hubspot.client_id' => 'hs', 'services.hubspot.client_secret' => 'hs-secret',
            'services.salesforce.client_id' => 'sf', 'services.salesforce.client_secret' => 's', 'services.zoho.client_id' => 'z', 'services.zoho.client_secret' => 's']);
        Http::preventStrayRequests();
        $this->answer = fn () => Http::response([]);
        Http::fake(function ($r) {
            $this->calls[] = ['method' => $r->method(), 'url' => $r->url(), 'data' => $r->data()];

            return ($this->answer)($r, strtok($r->url(), '?'));
        });
    }

    private function sent(string $method, string $part): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === $method && str_contains($c['url'], $part)));
    }

    private function connectHubspot(): void
    {
        $this->inTenant(fn () => HubspotConnection::create(['hub_id' => '4242', 'access_token_encrypted' => 'hs-access', 'refresh_token_encrypted' => 'hs-refresh', 'expiry_date' => now()->addHour()]));
    }

    private function account(string $provider, array $more = []): ConnectedAccount
    {
        return $this->inTenant(fn () => ConnectedAccount::create($more + ['provider' => $provider, 'external_id' => 'x', 'access_token_encrypted' => 'T', 'refresh_token_encrypted' => null,
            'base_url' => $provider === 'zoho' ? 'https://www.zohoapis.in' : 'https://acme.my.salesforce.com']));
    }

    /** Signs in as someone in a new workspace (the guard remembers the previous user otherwise). */
    private function switchUser(array $roles): void
    {
        Tenant::set(null);
        $this->app['auth']->forgetGuards();
        $this->createTenant($roles);
    }

    private function customHubspotMap(): array
    {
        return [
            ['source' => 'first_name', 'target' => 'firstname'], ['source' => 'last_name', 'target' => 'lastname'],
            ['source' => 'phone', 'target' => 'mobilephone'], ['source' => 'email', 'target' => 'email'],
            ['source' => 'lifecycle_stage', 'target' => 'lifecyclestage'], ['source' => 'tags', 'target' => 'omni_tags'],
            ['source' => 'attribute:City', 'target' => 'city'],
        ];
    }

    public function test_hubspot_fields_are_listed_and_a_mapping_is_checked_and_saved(): void
    {
        $this->createTenant();
        $h = $this->authHeaders();
        $this->getJson('/api/v1/connectors/hubspot/field-mapping', $h)->assertStatus(409);
        $this->connectHubspot();
        $this->inTenant(fn () => AttributeKey::create(['name' => 'City']));
        $this->answer = fn ($r, $url) => str_ends_with($url, '/crm/v3/properties/contacts') ? Http::response(self::HUBSPOT_PROPERTIES) : Http::response([]);

        $data = $this->getJson('/api/v1/connectors/hubspot/field-mapping', $h)->assertOk()->json('data');
        $this->assertTrue($data['is_default']);
        $this->assertSame([['source' => 'first_name', 'target' => 'firstname'], ['source' => 'last_name', 'target' => 'lastname'], ['source' => 'phone', 'target' => 'phone']], $data['mapping']);
        $names = array_column($data['crm_fields'], 'name');
        $this->assertContains('mobilephone', $names);
        $this->assertNotContains('hs_object_id', $names, 'read-only properties cannot be chosen');
        $this->assertNotContains('num_notes', $names);
        $this->assertNotContains('secret', $names);
        $this->assertContains('attribute:City', array_column($data['our_fields'], 'key'));
        $this->assertFalse($data['needs_reconnect']);

        $put = fn (?array $map) => $this->putJson('/api/v1/connectors/hubspot/field-mapping', ['mapping' => $map], $h);
        $put([['source' => 'phone', 'target' => 'hs_object_id']])->assertStatus(422)->assertJsonValidationErrors('mapping.0.target');
        $put([['source' => 'phone', 'target' => 'phone'], ['source' => 'email', 'target' => 'phone']])->assertStatus(422)->assertJsonValidationErrors('mapping.1.target');
        $put([['source' => 'email', 'target' => 'email']])->assertStatus(422)->assertJsonValidationErrors('mapping');
        $put([['source' => 'attribute:Nope', 'target' => 'city'], ['source' => 'phone', 'target' => 'phone']])->assertStatus(422)->assertJsonValidationErrors('mapping.0.source');

        $put($this->customHubspotMap())->assertOk()->assertJsonPath('data.is_default', false)->assertJsonPath('data.mapping.2.target', 'mobilephone');
        $this->assertSame($this->customHubspotMap(), $this->inTenant(fn () => HubspotConnection::query()->value('field_map')));

        // Saving the built-in list, or null, goes back to the built-in matching.
        $put(null)->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertNull($this->inTenant(fn () => HubspotConnection::query()->value('field_map')));
    }

    public function test_only_administrators_change_mappings_and_workspaces_stay_apart(): void
    {
        $this->createTenant();
        $this->connectHubspot();
        $ownerBusiness = $this->business;
        $this->answer = fn ($r, $url) => str_ends_with($url, '/crm/v3/properties/contacts') ? Http::response(self::HUBSPOT_PROPERTIES) : Http::response([]);
        $this->putJson('/api/v1/connectors/hubspot/field-mapping', ['mapping' => $this->customHubspotMap()], $this->authHeaders())->assertStatus(422); // City attribute missing here
        $this->putJson('/api/v1/connectors/hubspot/field-mapping', ['mapping' => [['source' => 'phone', 'target' => 'mobilephone']]], $this->authHeaders())->assertOk();

        $this->switchUser(['operator']);
        $this->getJson('/api/v1/connectors/hubspot/field-mapping', $this->authHeaders())->assertForbidden();
        $this->putJson('/api/v1/connectors/hubspot/field-mapping', ['mapping' => null], $this->authHeaders())->assertForbidden();
        $this->getJson('/api/v1/connected-accounts/salesforce/field-mapping', $this->authHeaders())->assertForbidden();

        $this->switchUser(['owner']); // another workspace: no HubSpot of its own
        $this->getJson('/api/v1/connectors/hubspot/field-mapping', $this->authHeaders())->assertStatus(409);
        $this->putJson('/api/v1/connectors/hubspot/field-mapping', ['mapping' => null], $this->authHeaders())->assertStatus(409);
        $this->assertSame([['source' => 'phone', 'target' => 'mobilephone']], HubspotConnection::withoutGlobalScopes()->where('business_id', $ownerBusiness->id)->value('field_map'));
    }

    public function test_hubspot_contacts_are_sent_and_read_through_the_mapping_without_echoes(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $h = $this->authHeaders();
        $this->connectHubspot();
        $this->inTenant(fn () => AttributeKey::create(['name' => 'City']));
        $this->inTenant(fn () => HubspotConnection::query()->first()->update(['field_map' => $this->customHubspotMap()]));
        $contact = $this->makeContact('919800000009', ['name' => 'Asha Patel', 'email' => 'asha@example.com', 'lifecycle_stage' => 'customer', 'attributes' => ['City' => 'Pune']]);
        $this->inTenant(fn () => HubspotContactLink::create(['contact_id' => $contact->id, 'hubspot_contact_id' => '55']));
        $this->answer = fn () => Http::response(['id' => '55', 'properties' => []]);

        // An e-mail change matters now that the mapping sends e-mails.
        $this->patchJson('/api/v1/contacts/'.$contact->id, ['email' => 'asha@new.example'], $h)->assertOk();
        $patches = $this->sent('PATCH', '/crm/v3/objects/contacts/55');
        $this->assertCount(1, $patches);
        $this->assertSame(['firstname' => 'Asha', 'lastname' => 'Patel', 'mobilephone' => '+919800000009', 'email' => 'asha@new.example',
            'lifecyclestage' => 'customer', 'omni_tags' => '', 'city' => 'Pune'], $patches[0]['data']['properties']);
        // Saved again unchanged: the fingerprint stops a second send.
        $this->inTenant(fn () => app(HubspotSyncService::class)->exportContact($contact->id));
        $this->assertCount(1, $this->sent('PATCH', '/crm/v3/objects/contacts/55'));

        // A new contact is looked up by the mapped phone property, then created with the mapped fields.
        $this->answer = fn ($r, $url) => match (true) {
            str_ends_with($url, '/contacts/search') => Http::response(['results' => []]),
            default => Http::response(['id' => '88']),
        };
        $new = $this->makeContact('919811100000', ['name' => 'Ravi', 'email' => 'ravi@example.com']);
        $this->inTenant(fn () => app(HubspotSyncService::class)->exportContact($new->id));
        $search = $this->sent('POST', '/contacts/search')[0]['data'];
        $this->assertSame('mobilephone', $search['filterGroups'][0]['filters'][0]['propertyName']);
        $this->assertContains('city', $search['properties']);
        $created = collect($this->calls)->first(fn ($c) => $c['method'] === 'POST' && str_ends_with($c['url'], '/crm/v3/objects/contacts'))['data']['properties'];
        $this->assertSame(['Ravi', '', 'ravi@example.com', 'lead'], [$created['firstname'], $created['lastname'], $created['email'], $created['lifecyclestage']]);

        // Coming from HubSpot: the mapped fields are read in and nothing is sent back.
        $this->answer = fn () => Http::response(['id' => '55', 'properties' => [
            'firstname' => 'Asha', 'lastname' => 'Rao', 'mobilephone' => '+91 98000 00009', 'email' => 'asha@rao.example', 'lifecyclestage' => 'opportunity', 'city' => 'Mumbai', 'omni_tags' => 'x',
        ]]);
        Bus::fake([SyncHubspotContact::class]);
        $this->inTenant(fn () => app(HubspotSyncService::class)->pullContact('55'));
        $fresh = $contact->fresh();
        $this->assertSame(['Asha Rao', 'asha@rao.example', 'opportunity', ['City' => 'Mumbai']], [$fresh->name, $fresh->email, $fresh->lifecycle_stage, $fresh->attributes]);
        Bus::assertNotDispatched(SyncHubspotContact::class);
        $get = collect($this->calls)->last(fn ($c) => $c['method'] === 'GET' && str_contains($c['url'], '/contacts/55'));
        $this->assertStringContainsString('mobilephone', urldecode($get['url']));
        // The same answer again is recognised as already applied.
        $this->assertSame('skipped', $this->inTenant(fn () => app(HubspotSyncService::class)->upsertFromHubspot(['id' => '55', 'properties' => [
            'firstname' => 'Asha', 'lastname' => 'Rao', 'mobilephone' => '+91 98000 00009', 'email' => 'asha@rao.example', 'lifecyclestage' => 'opportunity', 'city' => 'Mumbai', 'omni_tags' => 'x',
        ]])));
    }

    public function test_without_a_mapping_hubspot_ignores_fields_it_does_not_hold(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->connectHubspot();
        $contact = $this->makeContact('919800000009');
        Bus::fake([SyncHubspotContact::class]);
        $this->inTenant(fn () => $contact->fresh()->update(['email' => 'x@example.com', 'lifecycle_stage' => 'customer']));
        Bus::assertNotDispatched(SyncHubspotContact::class);
        $this->inTenant(fn () => HubspotConnection::query()->first()->update(['field_map' => [['source' => 'phone', 'target' => 'phone'], ['source' => 'email', 'target' => 'email']]]));
        $this->inTenant(fn () => $contact->fresh()->update(['email' => 'y@example.com']));
        Bus::assertDispatched(SyncHubspotContact::class);
    }

    public function test_salesforce_mapping_needs_its_required_fields_and_is_used_when_sending(): void
    {
        $this->createTenant();
        $h = $this->authHeaders();
        $this->getJson('/api/v1/connected-accounts/salesforce/field-mapping', $h)->assertStatus(409);
        $this->account('salesforce');
        $describe = ['fields' => [
            ['name' => 'Id', 'label' => 'Contact ID', 'type' => 'id', 'createable' => false, 'updateable' => false, 'nillable' => false],
            ['name' => 'FirstName', 'label' => 'First Name', 'type' => 'string', 'createable' => true, 'updateable' => true, 'nillable' => true],
            ['name' => 'LastName', 'label' => 'Last Name', 'type' => 'string', 'createable' => true, 'updateable' => true, 'nillable' => false, 'defaultedOnCreate' => false],
            ['name' => 'MobilePhone', 'label' => 'Mobile Phone', 'type' => 'phone', 'createable' => true, 'updateable' => true, 'nillable' => true],
            ['name' => 'Email', 'label' => 'Email', 'type' => 'email', 'createable' => true, 'updateable' => true, 'nillable' => true],
            ['name' => 'Lifecycle__c', 'label' => 'Stage', 'type' => 'picklist', 'createable' => true, 'updateable' => true, 'nillable' => true],
            ['name' => 'Name', 'label' => 'Full Name', 'type' => 'string', 'createable' => false, 'updateable' => false, 'nillable' => false],
            ['name' => 'AccountId', 'label' => 'Account', 'type' => 'reference', 'createable' => true, 'updateable' => true, 'nillable' => true],
        ]];
        $this->answer = fn ($r, $url) => match (true) {
            str_ends_with($url, '/sobjects/Contact/describe') => Http::response($describe),
            str_ends_with($url, '/parameterizedSearch') => Http::response(['searchRecords' => []]),
            str_ends_with($url, '/sobjects/Contact') => Http::response(['id' => '003NEW', 'success' => true], 201),
            default => Http::response([], 204),
        };
        $data = $this->getJson('/api/v1/connected-accounts/salesforce/field-mapping', $h)->assertOk()->json('data');
        $this->assertSame(['Email', 'FirstName', 'LastName', 'Lifecycle__c', 'MobilePhone'], collect($data['crm_fields'])->pluck('name')->sort()->values()->all());
        $this->assertTrue(collect($data['crm_fields'])->firstWhere('name', 'LastName')['required']);
        $this->assertSame('MobilePhone', $data['mapping'][2]['target']);

        $put = fn (?array $map) => $this->putJson('/api/v1/connected-accounts/salesforce/field-mapping', ['mapping' => $map], $h);
        $put([['source' => 'phone', 'target' => 'MobilePhone']])->assertStatus(422)->assertJsonValidationErrors('mapping'); // LastName missing
        $put([['source' => 'last_name', 'target' => 'LastName'], ['source' => 'company', 'target' => 'AccountId']])->assertStatus(422);
        $put([['source' => 'last_name', 'target' => 'LastName'], ['source' => 'company', 'target' => 'FirstName']])->assertStatus(422)->assertJsonValidationErrors('mapping'); // no phone or e-mail
        $map = [['source' => 'name', 'target' => 'LastName'], ['source' => 'phone', 'target' => 'MobilePhone'], ['source' => 'lifecycle_stage', 'target' => 'Lifecycle__c']];
        $put($map)->assertOk()->assertJsonPath('data.is_default', false);
        $this->assertSame($map, $this->inTenant(fn () => ConnectedAccount::where('provider', 'salesforce')->sole()->settings['field_map']));

        $contact = $this->makeContact('919876543210', ['name' => 'Asha Rao', 'email' => 'asha@example.com', 'lifecycle_stage' => 'customer']);
        $created = $this->sent('POST', '/sobjects/Contact');
        $this->assertCount(1, $created);
        $this->assertSame(['LastName' => 'Asha Rao', 'MobilePhone' => '+919876543210', 'Lifecycle__c' => 'customer'], $created[0]['data']);
        // A lifecycle change is sent, because this mapping sends it.
        $this->inTenant(fn () => $contact->fresh()->update(['lifecycle_stage' => 'opportunity']));
        $this->assertSame('opportunity', $this->sent('PATCH', '/sobjects/Contact/003NEW')[0]['data']['Lifecycle__c'] ?? null);
        $this->assertSame('003NEW', $this->inTenant(fn () => CrmContactLink::sole()->external_id));
    }

    public function test_zoho_connected_without_the_fields_permission_asks_to_connect_again(): void
    {
        $this->createTenant();
        $h = $this->authHeaders();
        $this->account('zoho');
        $this->answer = fn ($r, $url) => str_ends_with($url, '/crm/v6/settings/fields')
            ? Http::response(['code' => 'OAUTH_SCOPE_MISMATCH', 'message' => 'invalid oauth scope to access this URL', 'status' => 'error'], 401)
            : Http::response([]);
        $this->getJson('/api/v1/connected-accounts/zoho/field-mapping', $h)->assertOk()
            ->assertJsonPath('data.needs_reconnect', true)->assertJsonPath('data.crm_fields', [])->assertJsonPath('data.is_default', true);
        $this->putJson('/api/v1/connected-accounts/zoho/field-mapping', ['mapping' => [['source' => 'phone', 'target' => 'Mobile']]], $h)->assertStatus(409);
        $this->assertSame('module=Contacts', parse_url($this->sent('GET', '/settings/fields')[0]['url'], PHP_URL_QUERY));

        $this->answer = fn ($r, $url) => Http::response(['fields' => [
            ['api_name' => 'Last_Name', 'field_label' => 'Last Name', 'data_type' => 'text', 'system_mandatory' => true],
            ['api_name' => 'Mobile', 'field_label' => 'Mobile', 'data_type' => 'phone'],
            ['api_name' => 'Full_Name', 'field_label' => 'Full Name', 'data_type' => 'text', 'field_read_only' => true],
            ['api_name' => 'Owner', 'field_label' => 'Owner', 'data_type' => 'ownerlookup'],
        ]]);
        $this->getJson('/api/v1/connected-accounts/zoho/field-mapping', $h)->assertOk()->assertJsonPath('data.needs_reconnect', false)->assertJsonCount(2, 'data.crm_fields');
        $this->putJson('/api/v1/connected-accounts/zoho/field-mapping', ['mapping' => [['source' => 'phone', 'target' => 'Mobile']]], $h)->assertStatus(422);
        $this->putJson('/api/v1/connected-accounts/zoho/field-mapping', ['mapping' => [['source' => 'last_name', 'target' => 'Last_Name'], ['source' => 'phone', 'target' => 'Mobile']]], $h)->assertOk();
    }
}
