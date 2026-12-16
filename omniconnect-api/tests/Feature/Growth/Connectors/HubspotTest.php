<?php

namespace Tests\Feature\Growth\Connectors;

use App\Jobs\Connectors\SyncHubspotContact;
use App\Models\Contact;
use App\Models\HubspotConnection;
use App\Models\HubspotContactLink;
use App\Services\Connectors\HubspotSyncService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

class HubspotTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.hubspot.client_id' => 'hs-client', 'services.hubspot.client_secret' => 'hs-secret']);
    }

    private function signed(string $uri, string $body): array
    {
        $ts = (string) (int) (microtime(true) * 1000);

        return [
            'X-HubSpot-Signature-v3' => base64_encode(hash_hmac('sha256', 'POST'.$uri.$body.$ts, 'hs-secret', true)),
            'X-HubSpot-Request-Timestamp' => $ts,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    private function connect(): void
    {
        $this->inTenant(fn () => HubspotConnection::create([
            'hub_id' => '4242', 'access_token_encrypted' => 'hs-access', 'refresh_token_encrypted' => 'hs-refresh',
            'expiry_date' => now()->addHour(),
        ]));
    }

    public function test_webhook_with_bad_signature_is_rejected(): void
    {
        $body = json_encode([['portalId' => 4242, 'objectId' => 1, 'subscriptionType' => 'contact.creation']]);
        $headers = $this->signed(url('/api/v1/connectors/hubspot/webhook'), $body);
        $headers['X-HubSpot-Signature-v3'] = base64_encode('forged');
        $this->call('POST', '/api/v1/connectors/hubspot/webhook', [], [], [], $this->server($headers), $body)->assertStatus(401);

        // stale timestamp is rejected even when correctly signed
        $ts = (string) ((int) (microtime(true) * 1000) - 600000);
        $stale = ['X-HubSpot-Signature-v3' => base64_encode(hash_hmac('sha256', 'POST'.url('/api/v1/connectors/hubspot/webhook').$body.$ts, 'hs-secret', true)),
            'X-HubSpot-Request-Timestamp' => $ts, 'Content-Type' => 'application/json'];
        $this->call('POST', '/api/v1/connectors/hubspot/webhook', [], [], [], $this->server($stale), $body)->assertStatus(401);

        $this->postJson('/api/v1/connectors/hubspot/workflow-action', ['origin' => ['portalId' => 4242]])->assertStatus(401);
    }

    public function test_signed_webhook_imports_the_contact(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->connect();
        Http::fake(['api.hubapi.com/crm/v3/objects/contacts/77*' => Http::response([
            'id' => '77', 'properties' => ['firstname' => 'Ravi', 'lastname' => 'K', 'phone' => '+91 98111 22233'],
        ])]);

        $body = json_encode([['portalId' => 4242, 'objectId' => 77, 'subscriptionType' => 'contact.creation']]);
        $this->call('POST', '/api/v1/connectors/hubspot/webhook', [], [], [],
            $this->server($this->signed(url('/api/v1/connectors/hubspot/webhook'), $body)), $body)->assertOk();

        $contact = Contact::withoutGlobalScopes()->where('wa_id', '919811122233')->firstOrFail();
        $this->assertSame('Ravi K', $contact->name);
        $this->assertSame('HubSpot', $contact->source);
        $this->assertSame('77', HubspotContactLink::withoutGlobalScopes()->value('hubspot_contact_id'));
    }

    public function test_contact_edited_in_the_app_is_updated_in_hubspot_once(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->connect();
        $contact = $this->makeContact('919800000009');
        $this->inTenant(fn () => HubspotContactLink::create(['contact_id' => $contact->id, 'hubspot_contact_id' => '55']));
        Http::fake(['api.hubapi.com/*' => Http::response(['id' => '55', 'properties' => []])]);

        $this->patchJson('/api/v1/contacts/'.$contact->id, ['name' => 'Asha Patel'], $this->authHeaders())->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/contacts/55')
            && $r['properties']['firstname'] === 'Asha' && $r['properties']['lastname'] === 'Patel');

        // a change HubSpot does not hold is not sent
        $this->inTenant(fn () => $contact->fresh()->update(['notes' => 'VIP']));
        Http::assertSentCount(1);
    }

    public function test_change_coming_from_hubspot_is_not_sent_back(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->connect();
        $contact = $this->makeContact('919811122233');
        $this->inTenant(fn () => HubspotContactLink::create(['contact_id' => $contact->id, 'hubspot_contact_id' => '77']));
        Http::fake(['api.hubapi.com/*' => Http::response([
            'id' => '77', 'properties' => ['firstname' => 'Ravi', 'lastname' => 'New', 'phone' => '+91 98111 22233'],
        ])]);
        Bus::fake([SyncHubspotContact::class]);

        $this->inTenant(fn () => app(HubspotSyncService::class)->pullContact('77'));

        $this->assertSame('Ravi New', $contact->fresh()->name);
        Bus::assertNotDispatched(SyncHubspotContact::class);
    }

    public function test_workflow_action_sends_template(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->connect();
        $contact = $this->makeContact('919800000009');
        $this->inTenant(fn () => HubspotContactLink::create(['contact_id' => $contact->id, 'hubspot_contact_id' => '55']));
        $this->makeTemplate('order_update');

        $body = json_encode(['origin' => ['portalId' => 4242], 'object' => ['objectId' => 55], 'inputFields' => ['templateName' => 'order_update']]);
        $this->call('POST', '/api/v1/connectors/hubspot/workflow-action', [], [], [],
            $this->server($this->signed(url('/api/v1/connectors/hubspot/workflow-action'), $body)), $body)
            ->assertOk()->assertJsonPath('outputFields.message', 'WhatsApp template sent.');
        $this->assertSame('out.sendTemplate', self::$sent[0][0]);
    }

    public function test_connect_status_and_disconnect(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $url = $this->getJson('/api/v1/connectors/hubspot/connect', $this->authHeaders())->assertOk()->json('data.url');
        $this->assertStringStartsWith('https://app.hubspot.com/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        // Must equal the required scopes of the HubSpot app; "automation" no longer exists at HubSpot.
        $this->assertSame('oauth crm.objects.contacts.read crm.objects.contacts.write', $q['scope']);

        Http::fake([
            'api.hubapi.com/oauth/v1/token' => Http::response(['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 1800]),
            'api.hubapi.com/oauth/v1/access-tokens/*' => Http::response(['hub_id' => 99, 'hub_domain' => 'x.hubspot.com', 'user' => 'a@b.c']),
            'api.hubapi.com/oauth/v1/refresh-tokens/*' => Http::response(null, 204),
        ]);
        $this->get('/api/v1/connectors/hubspot/callback?code=abc&state='.urlencode($q['state']))
            ->assertRedirectContains('hubspot=connected');
        $this->get('/api/v1/connectors/hubspot/callback?code=abc&state=forged')->assertRedirectContains('hubspot=error');

        $this->getJson('/api/v1/connectors/hubspot/status', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.connected', true)->assertJsonPath('data.hub_id', '99');
        $this->assertSame('at', HubspotConnection::withoutGlobalScopes()->first()->access_token_encrypted);
        $this->postJson('/api/v1/connectors/hubspot/disconnect', [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/connectors/hubspot/status', $this->authHeaders())->assertJsonPath('data.connected', false);
    }

    public function test_unconfigured_connect_returns_501(): void
    {
        config(['services.hubspot.client_id' => null]);
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->getJson('/api/v1/connectors/hubspot/connect', $this->authHeaders())->assertStatus(501);
    }

    private function server(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $v;
        }

        return $server;
    }
}
