<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * Connectors dashboard (front: src/components/connectors/*) contract tests: every request uses the exact payload the
 * screens send and asserts the response fields the screens read.
 */
class ConnectorDashboardContractTest extends GrowthTestCase
{
    private function bearer(string $raw): array
    {
        return ['Authorization' => 'Bearer '.$raw, 'Accept' => 'application/json'];
    }

    public function test_api_token_dialog_create_list_public_call_logs_and_revoke(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);

        // Create dialog: scopes come from GET /scopes (grouped), flattened by the dialog.
        $groups = $this->getJson('/api/v1/connectors/api/scopes', $this->authHeaders())->assertOk()->json('data');
        $this->assertSame(['group', 'scopes'], array_keys($groups[0]));
        $this->assertSame(['scope', 'description'], array_keys($groups[0]['scopes'][0]));
        $picked = array_column($groups[0]['scopes'], 'scope'); // "Select all" on Contacts

        // Exact dialog payload: trimmed name, scopes, end-of-day ISO expiry.
        $expires = now()->addDays(30)->endOfDay()->toIso8601ZuluString();
        $created = $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'CRM sync', 'scopes' => $picked, 'expires_at' => $expires], $this->authHeaders())
            ->assertCreated();
        $raw = $created->json('data.token');
        $this->assertStringStartsWith('wa_live_', $raw);
        $this->assertStringStartsWith($created->json('data.token_prefix'), $raw);
        $this->assertSame('active', $created->json('data.status'));

        // "Never expires": expires_at null.
        $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'Website', 'scopes' => ['messages:send'], 'expires_at' => null], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.expires_at', null);

        // List: `data` is still an array of rows (now paginated), fields the table renders, never the secret.
        $list = $this->getJson('/api/v1/connectors/api/tokens', $this->authHeaders())->assertOk()->json('data');
        $this->assertCount(2, $list);
        foreach (['id', 'name', 'token_prefix', 'scopes', 'status', 'last_used_at', 'expires_at', 'revoked_at', 'usage_count', 'created_at'] as $key) {
            $this->assertArrayHasKey($key, $list[0]);
        }
        $this->assertArrayNotHasKey('token', $list[0]);

        // The token works on the public API.
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertOk()->assertJsonPath('success', true);

        // API logs page: the row carries endpoint/ip/time + token name and is searchable by path.
        $this->app['auth']->forgetGuards();
        $logs = $this->getJson('/api/v1/connectors/api/logs?page=1&per_page=50&search=public%2Fcontacts', $this->authHeaders())->assertOk();
        $this->assertGreaterThanOrEqual(1, $logs->json('pagination.total'));
        $row = $logs->json('data.0');
        $this->assertSame('CRM sync', $row['token_name']);
        $this->assertSame('GET', $row['method']);
        $this->assertStringContainsString('public/contacts', $row['endpoint']);
        $this->assertSame(200, $row['status_code']);
        $this->assertArrayHasKey('response_time_ms', $row);
        $this->assertArrayHasKey('ip_address', $row);
        $this->getJson('/api/v1/connectors/api/logs?page=1&per_page=50&search=nothing-matches', $this->authHeaders())
            ->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson('/api/v1/connectors/api/logs?page=1&per_page=50&status=success', $this->authHeaders())->assertOk();

        // Usage / limits cards.
        $usage = $this->getJson('/api/v1/connectors/api/usage', $this->authHeaders())->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $usage['monthly_used']);
        $this->assertArrayHasKey('failed_calls', $usage);
        $limits = $this->getJson('/api/v1/connectors/api/limits', $this->authHeaders())->assertOk()->json('data');
        $this->assertIsInt($limits['rate_limit_window_seconds']);
        $this->assertArrayHasKey('general', $limits['rate_limits_by_group']);

        // Revoke: status flips, public calls stop working.
        $id = $created->json('data.id');
        $this->deleteJson("/api/v1/connectors/api/tokens/{$id}", [], $this->authHeaders())->assertOk();
        // The default (active) list drops it; the Revoked filter shows it.
        $active = $this->getJson('/api/v1/connectors/api/tokens?page=1&per_page=20', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('counts.active', 1)->assertJsonPath('counts.revoked', 1)->assertJsonPath('counts.all', 2);
        $this->assertNull(collect($active->json('data'))->firstWhere('id', $id));
        $revoked = $this->getJson('/api/v1/connectors/api/tokens?page=1&per_page=20&status=revoked', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)->json('data');
        $after = collect($revoked)->firstWhere('id', $id);
        $this->assertSame('revoked', $after['status']);
        $this->assertNotNull($after['revoked_at']);
        $this->assertCount(2, $this->getJson('/api/v1/connectors/api/tokens?status=all', $this->authHeaders())->json('data'));
        // Pagination and search.
        $this->getJson('/api/v1/connectors/api/tokens?status=all&per_page=1&page=2', $this->authHeaders())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('pagination.total_pages', 2);
        $this->getJson('/api/v1/connectors/api/tokens?status=all&search=website', $this->authHeaders())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Website');
        $this->getJson('/api/v1/connectors/api/tokens?status=bogus', $this->authHeaders())->assertStatus(422);
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertStatus(401);
    }

    public function test_webhook_create_edit_toggle_secret_test_delivery_and_logs(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);

        $events = $this->getJson('/api/v1/connectors/webhooks/events', $this->authHeaders())->assertOk()->json('data');
        $this->assertSame(['value', 'label'], array_keys($events[0]));
        $this->getJson('/api/v1/connectors/webhooks/numbers', $this->authHeaders())->assertOk()
            ->assertJsonStructure(['data' => [['id', 'display_name', 'phone_number']]]);

        // Create — exact form payload (secret left empty → omitted → generated).
        $created = $this->postJson('/api/v1/connectors/webhooks', [
            'name' => 'Order system',
            'url' => 'https://hooks.example.com/omni',
            'status' => 'enabled',
            'event_types' => ['message_received', 'message_read'],
        ], $this->authHeaders())->assertCreated();
        $id = $created->json('data.id');
        $this->assertSame('Order system', $created->json('data.name'));
        $this->assertSame('enabled', $created->json('data.status'));
        $this->assertSame(['message_received', 'message_read'], $created->json('data.event_types'));
        $secret = $created->json('data.secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertSame('X-OmniConnect-Signature', $created->json('data.signature_header'));

        // List renders name/status/event_types and is searchable by name.
        $this->getJson('/api/v1/connectors/webhooks?page=1&per_page=20&search=Order', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Order system');

        // Edit — the form sends everything again, secret empty → omitted → unchanged.
        $this->patchJson("/api/v1/connectors/webhooks/{$id}", [
            'name' => 'Orders v2',
            'url' => 'https://hooks.example.com/omni2',
            'status' => 'enabled',
            'event_types' => ['message_received'],
        ], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.name', 'Orders v2')->assertJsonPath('data.secret', $secret)->assertJsonPath('data.event_types', ['message_received']);

        // Edit with a custom secret.
        $this->patchJson("/api/v1/connectors/webhooks/{$id}", [
            'name' => null, 'url' => 'https://hooks.example.com/omni2', 'status' => 'enabled', 'event_types' => ['message_received'],
            'secret' => 'my-own-secret-value-123',
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.secret', 'my-own-secret-value-123')->assertJsonPath('data.name', null);

        // Toggle switch.
        $this->patchJson("/api/v1/connectors/webhooks/{$id}", ['status' => 'disabled'], $this->authHeaders())->assertOk()->assertJsonPath('data.status', 'disabled');

        // Secret dialog → regenerate.
        $regen = $this->patchJson("/api/v1/connectors/webhooks/{$id}", ['regenerate_secret' => true], $this->authHeaders())->assertOk();
        $newSecret = $regen->json('data.secret');
        $this->assertNotSame('my-own-secret-value-123', $newSecret);

        // Send test delivery (works even while disabled), signed with the current secret.
        Http::fake(['hooks.example.com/*' => Http::sequence()->push('{"ok":true}', 200)->push('nope', 500)]);
        $test = $this->postJson("/api/v1/connectors/webhooks/{$id}/test", [], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.success', true)->assertJsonPath('data.status_code', 200)
            ->assertJsonPath('data.event_type', 'test')->assertJsonPath('data.response_body', '{"ok":true}');
        Http::assertSent(function (HttpRequest $req) use ($newSecret) {
            $ts = $req->header('X-OmniConnect-Timestamp')[0];

            return $req->url() === 'https://hooks.example.com/omni2'
                && $req->header('X-OmniConnect-Signature')[0] === 'sha256='.hash_hmac('sha256', $ts.'.'.$req->body(), $newSecret)
                && json_decode($req->body(), true)['event'] === 'test';
        });

        // Failing endpoint → success false, still logged.

        $this->postJson("/api/v1/connectors/webhooks/{$id}/test", [], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.success', false)->assertJsonPath('data.status_code', 500);

        // Logs page: filter by webhook + event_type (incl. "test"), fields the table reads.
        $logs = $this->getJson("/api/v1/connectors/webhooks/logs?page=1&per_page=50&webhook_id={$id}&event_type=test", $this->authHeaders())->assertOk();
        $logs->assertJsonPath('pagination.total', 2);
        foreach (['id', 'url', 'event_type', 'status_code', 'retries_count', 'request_payload', 'response_body', 'last_attempt_at', 'created_at'] as $key) {
            $this->assertArrayHasKey($key, $logs->json('data.0'));
        }
        $this->getJson('/api/v1/connectors/webhooks/logs?page=1&per_page=50&search=omni2', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 2);
        $this->assertSame(2, ConnectorWebhookLog::withoutGlobalScopes()->count());

        // Test on an unknown webhook → 404; delete.
        $this->postJson('/api/v1/connectors/webhooks/'.\Illuminate\Support\Str::uuid().'/test', [], $this->authHeaders())->assertNotFound();
        $this->deleteJson("/api/v1/connectors/webhooks/{$id}", [], $this->authHeaders())->assertOk();
        $this->assertSame(0, ConnectorWebhook::withoutGlobalScopes()->count());
    }

    public function test_hubspot_status_connect_sync_and_disconnect_payloads(): void
    {
        config(['services.hubspot.client_id' => 'hs-client', 'services.hubspot.client_secret' => 'hs-secret', 'services.hubspot.redirect_uri' => 'https://api.example.com/cb']);
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);

        $this->getJson('/api/v1/connectors/hubspot/status', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.connected', false)->assertJsonPath('data.configured', true);
        $url = $this->getJson('/api/v1/connectors/hubspot/connect', $this->authHeaders())->assertOk()->json('data.url');
        $this->assertStringContainsString('hubspot.com', $url);

        // Sync without a connection → 400 with a readable message (front shows it as a toast).
        $this->postJson('/api/v1/connectors/hubspot/sync', [], $this->authHeaders())->assertStatus(400)->assertJsonPath('success', false);

        $this->inTenant(fn () => \App\Models\HubspotConnection::create([
            'hub_id' => '4242', 'hub_domain' => 'acme.hubspot.com', 'account_email' => 'ops@acme.test',
            'access_token_encrypted' => 'hs-access', 'refresh_token_encrypted' => 'hs-refresh', 'expiry_date' => now()->addHour(),
        ]));
        $this->getJson('/api/v1/connectors/hubspot/status', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.connected', true)->assertJsonPath('data.email', 'ops@acme.test')->assertJsonPath('data.hub_domain', 'acme.hubspot.com');

        Http::fake([
            'api.hubapi.com/crm/v3/objects/contacts*' => Http::response(['results' => []], 200),
            'api.hubapi.com/*' => Http::response([], 200),
        ]);
        $sync = $this->postJson('/api/v1/connectors/hubspot/sync', [], $this->authHeaders())->assertOk()->json('data');
        $this->assertSame(['created', 'updated', 'linked', 'skipped', 'failed'], array_keys($sync['imported']));
        $this->assertSame(['created', 'updated', 'linked', 'skipped', 'failed'], array_keys($sync['exported']));

        $this->postJson('/api/v1/connectors/hubspot/disconnect', [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/connectors/hubspot/status', $this->authHeaders())->assertOk()->assertJsonPath('data.connected', false);
    }
}
