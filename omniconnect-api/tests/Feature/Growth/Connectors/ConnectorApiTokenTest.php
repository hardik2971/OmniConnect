<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\ConnectorApiToken;
use App\Services\Connectors\ConnectorTokenService;
use Tests\Feature\Growth\GrowthTestCase;

class ConnectorApiTokenTest extends GrowthTestCase
{
    public function test_create_returns_plaintext_once_and_stores_only_the_hash(): void
    {
        $this->createTenant();

        $res = $this->postJson('/api/v1/connectors/api/tokens', [
            'name' => 'Zapier', 'scopes' => ['contacts:read', 'contacts:write'],
        ], $this->authHeaders())->assertCreated();

        $raw = $res->json('data.token');
        $this->assertStringStartsWith('wa_live_', $raw);
        $this->assertSame('active', $res->json('data.status'));
        $this->assertArrayNotHasKey('token_hash', $res->json('data'));

        $row = ConnectorApiToken::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(hash('sha256', $raw), $row->token_hash);
        $this->assertStringStartsWith($row->token_prefix, $raw);
        $this->assertStringNotContainsString($raw, json_encode($row->getAttributes()));

        // Listing never shows the secret again.
        $list = $this->getJson('/api/v1/connectors/api/tokens', $this->authHeaders())->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertArrayNotHasKey('token', $list->json('data.0'));
        $this->assertArrayNotHasKey('token_hash', $list->json('data.0'));
        $this->assertSame(0, $list->json('data.0.usage_count'));
    }

    public function test_validation_duplicate_names_and_unknown_scopes(): void
    {
        $this->createTenant();
        $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'A', 'scopes' => ['nope:read']], $this->authHeaders())
            ->assertStatus(422);
        $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'Dup', 'scopes' => ['contacts:read']], $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'dup', 'scopes' => ['contacts:read']], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_scopes_usage_limits_and_role_gate(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(5)]);
        $this->getJson('/api/v1/connectors/api/scopes', $this->authHeaders())->assertOk()->assertJsonPath('data.0.group', 'Contacts');
        $this->getJson('/api/v1/connectors/api/usage', $this->authHeaders())->assertOk()->assertJsonPath('data.total_calls', 0);
        $this->getJson('/api/v1/connectors/api/limits', $this->authHeaders())->assertOk()->assertJsonPath('data.active', true);

        $this->createTenant(['operator']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/connectors/api/tokens', $this->authHeaders())->assertForbidden();
    }

    public function test_revoke_is_tenant_scoped(): void
    {
        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $id = $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'T', 'scopes' => ['contacts:read']], $this->authHeaders())->json('data.id');
        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/v1/connectors/api/tokens/{$id}", [], $this->authHeaders())->assertNotFound();
        $this->assertNull(ConnectorApiToken::withoutGlobalScopes()->find($id)->revoked_at);
    }

    public function test_generated_tokens_are_unique_and_prefixed(): void
    {
        $a = ConnectorTokenService::generate();
        $b = ConnectorTokenService::generate();
        $this->assertNotSame($a['raw'], $b['raw']);
        $this->assertSame(hash('sha256', $a['raw']), $a['hash']);
        $this->assertSame(16, strlen($a['prefix']));
    }
}
