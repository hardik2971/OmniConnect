<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\ConnectorApiLog;
use App\Models\ConnectorApiToken;
use App\Models\ConnectorApiUsage;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Connectors\ConnectorTokenService;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Tests\Feature\Growth\GrowthTestCase;

/** `allowed_ips` on public API tokens. */
class ConnectorIpAllowListTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
    }

    private function token(array $extra = [])
    {
        return $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'T '.uniqid(), 'scopes' => ['contacts:read']] + $extra, $this->authHeaders());
    }

    private function callFrom(string $ip, string $raw, array $headers = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/v1/public/contacts', ['Authorization' => 'Bearer '.$raw, 'Accept' => 'application/json'] + $headers);
    }

    public function test_only_listed_addresses_and_ranges_may_use_the_token(): void
    {
        $res = $this->token(['allowed_ips' => ['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']])->assertCreated()
            ->assertJsonPath('data.allowed_ips', ['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']);
        $raw = $res->json('data.token');

        foreach (['203.0.113.10', '198.51.100.77', '2001:db8::5'] as $ip) {
            $this->callFrom($ip, $raw)->assertOk();
        }
        $used = ConnectorApiUsage::withoutGlobalScopes()->sum('total_calls');

        $this->callFrom('203.0.113.11', $raw)->assertForbidden()->assertJsonPath('code', 'IP_NOT_ALLOWED')->assertJsonPath('success', false);
        // A forged forwarding header does not help.
        $this->callFrom('203.0.113.11', $raw, ['X-Forwarded-For' => '203.0.113.10'])->assertForbidden();

        // Logged once per minute and address, and not counted against the quota.
        $this->assertSame(1, ConnectorApiLog::withoutGlobalScopes()->where('status_code', 403)->where('ip_address', '203.0.113.11')->count());
        $this->assertEquals($used, ConnectorApiUsage::withoutGlobalScopes()->sum('total_calls'));
    }

    public function test_list_can_be_changed_and_cleared_on_an_existing_token(): void
    {
        $res = $this->token()->assertCreated()->assertJsonPath('data.allowed_ips', []);
        [$id, $raw] = [$res->json('data.id'), $res->json('data.token')];
        $url = "/api/v1/connectors/api/tokens/{$id}";
        $this->callFrom('203.0.113.50', $raw)->assertOk();

        $this->patchJson($url, ['allowed_ips' => ['203.0.113.10', ' 203.0.113.10 ']], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.allowed_ips', ['203.0.113.10']);
        $this->callFrom('203.0.113.50', $raw)->assertForbidden();

        $this->patchJson($url, ['allowed_ips' => []], $this->authHeaders())->assertOk()->assertJsonPath('data.allowed_ips', []);
        $this->callFrom('203.0.113.50', $raw)->assertOk();

        $this->deleteJson($url, [], $this->authHeaders())->assertOk();
        $this->patchJson($url, ['allowed_ips' => []], $this->authHeaders())->assertNotFound();
    }

    public function test_validation_plan_and_tenant_rules(): void
    {
        foreach (['nope', '203.0.113.0/33', '203.0.113.1/', '300.1.1.1', '203.0.113.1/24/8'] as $bad) {
            $this->token(['allowed_ips' => [$bad]])->assertStatus(422);
        }
        $this->assertTrue(ConnectorTokenService::isValidIpRange('2001:db8::/64'));
        $id = $this->token()->json('data.id');
        $this->patchJson("/api/v1/connectors/api/tokens/{$id}", [], $this->authHeaders())->assertStatus(422);

        // A plan without the feature may clear a list but not set one.
        $this->seed(SubscriptionPlanSeeder::class);
        $plan = SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $plan->entitlements;
        $ent['features']['ip_whitelisting'] = false;
        $plan->update(['entitlements' => $ent]);
        $this->inTenant(fn () => Subscription::create(['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay']));
        $this->patchJson("/api/v1/connectors/api/tokens/{$id}", ['allowed_ips' => ['203.0.113.10']], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_UPGRADE_REQUIRED');
        $this->patchJson("/api/v1/connectors/api/tokens/{$id}", ['allowed_ips' => []], $this->authHeaders())->assertOk();

        // Another business cannot touch it.
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->app['auth']->forgetGuards();
        $this->patchJson("/api/v1/connectors/api/tokens/{$id}", ['allowed_ips' => ['203.0.113.10']], $this->authHeaders())->assertNotFound();
        $this->assertNull(ConnectorApiToken::withoutGlobalScopes()->find($id)->allowed_ips);
    }
}
