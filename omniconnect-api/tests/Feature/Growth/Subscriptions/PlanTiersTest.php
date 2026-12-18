<?php

namespace Tests\Feature\Growth\Subscriptions;

use App\Models\BillingDetail;
use App\Models\KnowledgeBase;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\PlanCatalog;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/** Plan tiers: catalogue, prices from config, per-tier gates, plan changes and isolation. */
class PlanTiersTest extends GrowthTestCase
{
    private const CREEM = 'https://test-api.creem.io';

    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        Http::preventStrayRequests();
        config([
            'services.razorpay.key_id' => 'rzp_test_key', 'services.razorpay.key_secret' => 'rzp_secret',
            'services.razorpay.plan_monthly' => 'plan_M', 'services.razorpay.plan_annual' => 'plan_A',
        ]);
        $this->seed(SubscriptionPlanSeeder::class);
    }

    /** Puts Starter on sale (INR + USD) and writes the plan rows again. */
    private function sellStarter(): void
    {
        config([
            'plans.tiers.starter.prices.monthly.INR' => 499, 'plans.tiers.starter.prices.monthly.USD' => 5.99,
            'plans.tiers.starter.razorpay.monthly' => 'plan_S_M',
            'plans.tiers.starter.creem.monthly.USD' => 'prod_s_m_usd',
            'services.creem.api_key' => 'creem_test_key', 'services.creem.product_monthly_usd' => 'prod_p_m_usd',
        ]);
        $this->seed(SubscriptionPlanSeeder::class);
    }

    private function subscribe(string $plan, array $attrs = []): Subscription
    {
        return $this->inTenant(fn () => Subscription::create($attrs + [
            'plan_name' => $plan, 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay', 'currency' => 'INR',
            'razorpay_subscription_id' => 'sub_'.uniqid(), 'current_start' => now()->subDays(10), 'current_end' => now()->addDays(20), 'total_count' => 12,
        ]));
    }

    private function billingDetails(string $country = 'India'): void
    {
        $this->inTenant(fn () => BillingDetail::create([
            'company_name' => 'Acme', 'address_line1' => '1 Road', 'city' => 'Surat', 'zip' => '395001', 'state' => 'Gujarat', 'country' => $country,
            'tax_id' => $country === 'India' ? '24ABCDE1234F1Z5' : null,
        ]));
    }

    private function knowledgeBases(int $n): void
    {
        $this->inTenant(function () use ($n) {
            for ($i = 0; $i < $n; $i++) {
                KnowledgeBase::create(['name' => 'KB '.$i.uniqid()]);
            }
        });
    }

    // ── Catalogue ────────────────────────────────────────────────────────────

    public function test_tiers_come_from_config_and_unpriced_tiers_are_not_purchasable(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(5)]);
        $res = $this->getJson('/api/v1/subscriptions/tiers', $this->authHeaders())->assertOk();

        $this->assertSame(['starter', 'pro', 'enterprise'], array_column($res->json('data.tiers'), 'plan_name'));
        $this->assertSame('pro', $res->json('data.current_plan'));
        // Pro: today's prices, sold through the old Razorpay keys.
        $this->assertSame(100000, $res->json('data.tiers.1.prices.monthly.INR.amount'));
        $this->assertTrue($res->json('data.tiers.1.prices.monthly.INR.purchasable'));
        $this->assertFalse($res->json('data.tiers.1.contact_only'));
        // Starter and Enterprise have no price yet: "contact us", never free.
        foreach ([0, 2] as $i) {
            $this->assertTrue($res->json("data.tiers.$i.contact_only"));
            $this->assertNull($res->json("data.tiers.$i.prices.monthly.INR.amount"));
            $this->assertFalse($res->json("data.tiers.$i.prices.monthly.INR.purchasable"));
        }
        $this->assertSame(5000, $res->json('data.tiers.0.limits.contacts_max'));
        $this->assertFalse($res->json('data.tiers.0.features.developer_api'));
        $this->assertSame(5000, $res->json('data.tiers.2.limits.ai_replies_per_month'));
        // The public plan list keeps only priced rows (unchanged for the old screens).
        $this->assertSame(['pro', 'pro'], array_column($this->getJson('/api/v1/subscriptions/plans')->json('data'), 'plan_name'));

        $this->assertNull(PlanCatalog::price('starter', 'monthly', 'INR'));
        config(['plans.tiers.starter.prices.monthly.INR' => '0']);
        $this->assertNull(PlanCatalog::price('starter', 'monthly', 'INR'), 'zero is "not set", never free');
        config(['plans.tiers.starter.prices.monthly.INR' => '499.50']);
        $this->assertSame(49950, PlanCatalog::price('starter', 'monthly', 'INR'));
        $this->assertFalse(PlanCatalog::purchasable('starter', 'monthly', 'INR'), 'a price without a gateway id is not on sale');
    }

    public function test_checkout_refuses_a_tier_with_no_price(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(5)]);
        $this->billingDetails();
        // A Razorpay plan id but no price: refused before calling Razorpay.
        config(['plans.tiers.starter.razorpay.monthly' => 'plan_S_M']);
        $this->seed(SubscriptionPlanSeeder::class);
        Http::fake();

        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'starter', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('message', "The Starter plan isn't on sale yet. Contact us to get it.");
        Http::assertNothingSent();
        $this->assertSame(0, Subscription::system()->where('business_id', $this->business->id)->count());
    }

    public function test_priced_starter_checks_out_through_razorpay(): void
    {
        $this->sellStarter();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(5)]);
        $this->billingDetails();
        Http::fake(['api.razorpay.com/v1/subscriptions' => Http::response(['id' => 'sub_S', 'short_url' => 'https://rzp.io/i/s', 'total_count' => 12])]);

        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'starter', 'billing_cycle' => 'monthly'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.subscription.plan_name', 'starter');
        Http::assertSent(fn (HttpRequest $r) => $r['plan_id'] === 'plan_S_M');
    }

    // ── Existing subscribers and trials ──────────────────────────────────────

    public function test_existing_pro_subscriber_keeps_todays_limits_and_gets_every_new_feature(): void
    {
        $this->createTenant();
        $this->subscribe('pro');
        // A plan row written before the tiers existed (no new keys).
        $old = SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $old->entitlements;
        $ent['limits'] = array_intersect_key($ent['limits'], array_flip(['campaigns_per_month', 'automation_triggers_per_month', 'seats_included', 'api_calls_per_month', 'ai_replies_per_month', 'contacts_max']));
        $ent['features'] = array_fill_keys(['catalog', 'developer_api', 'scheduled_reports'], true);
        unset($ent['channel_types']);
        $old->update(['entitlements' => $ent, 'amount' => 100000]);

        $res = $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.plan', 'pro')->assertJsonPath('data.is_trial', false)
            ->assertJsonPath('data.limits.automation_triggers_per_month', 5000)
            ->assertJsonPath('data.limits.ai_replies_per_month', 1000)
            ->assertJsonPath('data.limits.api_calls_per_month', 20000000)
            ->assertJsonPath('data.limits.contacts_max', null)
            ->assertJsonPath('data.limits.channels_max', null)
            ->assertJsonPath('data.limits.api_keys_max', null);
        foreach (PlanCatalog::FEATURE_KEYS as $key) {
            $this->assertTrue($res->json('data.features.'.$key), $key);
        }
        $this->assertSame(PlanCatalog::CHANNEL_TYPES, $res->json('data.channel_types'));
        $this->assertSame(PlanCatalog::CHATBOT_NODE_TYPES, $res->json('data.chatbot_node_types'));

        // The price and gateway id of the row are what they were.
        $this->assertSame(100000, SubscriptionPlan::findFor('pro', 'monthly')->amount);
        $this->assertSame('plan_M', SubscriptionPlan::findFor('pro', 'monthly')->razorpay_plan_id);
    }

    public function test_trial_gets_pro_and_lapsed_account_gets_nothing(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(3)]);
        $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.plan', 'pro')->assertJsonPath('data.is_trial', true)
            ->assertJsonPath('data.features.comment_to_dm', true)->assertJsonPath('data.limits.ai_replies_per_month', 1000);
        $this->getJson('/api/v1/subscriptions/access', $this->authHeaders())->assertOk()->assertJsonPath('data.tier', 'pro');

        $this->business->update(['trial_ends_at' => now()->subDay()]);
        $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.plan', null)->assertJsonPath('data.features.comment_to_dm', false);
        $this->postJson('/api/v1/comment-automations', [], $this->authHeaders())->assertStatus(402)
            ->assertJsonPath('data.code', 'SUBSCRIPTION_REQUIRED');
    }

    // ── Starter gates ────────────────────────────────────────────────────────

    public function test_starter_features_are_refused_with_the_tier_that_has_them(): void
    {
        $this->createTenant();
        $this->subscribe('starter');

        $this->postJson('/api/v1/comment-automations', [], $this->authHeaders())->assertForbidden()
            ->assertJsonPath('data.code', 'PLAN_UPGRADE_REQUIRED')->assertJsonPath('data.feature', 'comment_to_dm')
            ->assertJsonPath('data.current_plan', 'starter')->assertJsonPath('data.required_plan', 'pro')
            ->assertJsonPath('message', 'Comment to DM is included from the Pro plan. Upgrade to use it.');
        $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'x', 'scopes' => ['contacts:read']], $this->authHeaders())->assertForbidden()
            ->assertJsonPath('data.feature', 'developer_api');
        $this->putJson('/api/v1/ai-providers/openai', ['api_key' => 'sk-test'], $this->authHeaders())->assertForbidden()
            ->assertJsonPath('data.feature', 'own_ai_keys');
        $this->postJson('/api/v1/phone/lines', [], $this->authHeaders())->assertForbidden()->assertJsonPath('data.feature', 'voice');
        $this->postJson('/api/v1/ads/accounts', [], $this->authHeaders())->assertForbidden()->assertJsonPath('data.feature', 'meta_ads');
        $this->getJson('/api/v1/connectors/hubspot/connect', $this->authHeaders())->assertForbidden()->assertJsonPath('data.feature', 'crm_integrations');
        $this->postJson('/api/v1/connected-accounts/salesforce/start', [], $this->authHeaders())->assertForbidden()->assertJsonPath('data.feature', 'crm_integrations');
        $this->postJson('/api/v1/connectors/webhooks', [], $this->authHeaders())->assertForbidden()->assertJsonPath('data.feature', 'webhooks');
        $this->postJson('/api/v1/channels', ['type' => 'email', 'name' => 'Support'], $this->authHeaders())->assertForbidden()
            ->assertJsonPath('data.feature', 'channel:email')->assertJsonPath('data.required_plan', 'pro');

        $ent = app(EntitlementService::class);
        $this->assertTrue($ent->check($this->business->id, 'channel:telegram')['allowed']);
        $this->assertFalse($ent->check($this->business->id, 'chatbot_node:webhook')['allowed']);
        $this->assertTrue($ent->check($this->business->id, 'chatbot_node:message')['allowed']);
        $this->assertFalse($ent->check($this->business->id, 'multi_channel_campaigns')['allowed']);
        $this->assertSame(0, $ent->limitFor($this->business->id, 'phone_lines_max'));
    }

    public function test_starter_count_limit_names_the_next_tier(): void
    {
        $this->createTenant();
        $this->subscribe('starter');

        $this->postJson('/api/v1/knowledge-bases', ['name' => 'First'], $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/knowledge-bases', ['name' => 'Second'], $this->authHeaders())->assertForbidden()
            ->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')->assertJsonPath('data.feature', 'knowledge_bases_max')
            ->assertJsonPath('data.limit', 1)->assertJsonPath('data.used', 1)->assertJsonPath('data.required_plan', 'pro')
            ->assertJsonPath('message', "You've reached your plan's limit (1). Upgrade to add more. The Pro plan allows more.");

        $usage = $this->getJson('/api/v1/subscriptions/usage', $this->authHeaders())->assertOk();
        $this->assertSame(['used' => 1, 'limit' => 1], $usage->json('data.knowledge_bases'));
        $this->assertSame(['used' => 0, 'limit' => 2], $usage->json('data.channels'));
    }

    public function test_pro_subscriber_passes_the_same_gates(): void
    {
        $this->createTenant();
        $this->subscribe('pro');
        $this->knowledgeBases(3);

        $this->postJson('/api/v1/knowledge-bases', ['name' => 'Fourth'], $this->authHeaders())->assertCreated();
        $ent = app(EntitlementService::class);
        foreach (['comment_to_dm', 'developer_api', 'own_ai_keys', 'voice', 'meta_ads', 'crm_integrations', 'webhooks', 'channel:email', 'multi_channel_campaigns', 'call_recordings'] as $key) {
            $this->assertTrue($ent->gate($this->business->id, $key)['allowed'], $key);
        }
        $this->assertTrue($ent->gate($this->business->id, 'api_keys_max')['allowed']);
    }

    // ── Plan changes ─────────────────────────────────────────────────────────

    public function test_downgrade_is_refused_while_usage_is_over_the_smaller_tier(): void
    {
        $this->sellStarter();
        $this->createTenant();
        $this->billingDetails();
        $this->subscribe('pro', ['razorpay_subscription_id' => 'sub_OLD']);
        $this->knowledgeBases(2);

        $this->getJson('/api/v1/subscriptions/change-preview?plan_name=starter&billing_cycle=monthly', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.direction', 'downgrade')->assertJsonPath('data.blocked', true)
            ->assertJsonPath('data.effective', 'next_cycle')
            ->assertJsonPath('data.over_limits.0.key', 'knowledge_bases_max')
            ->assertJsonPath('data.over_limits.0.used', 2)->assertJsonPath('data.over_limits.0.limit', 1);
        $preview = $this->getJson('/api/v1/subscriptions/change-preview?plan_name=starter&billing_cycle=monthly', $this->authHeaders())->json('data');
        $this->assertContains('comment_to_dm', array_column($preview['lost_features'], 'key'));

        $periodEnd = now()->addDays(20)->getTimestamp();
        Http::fake([
            'api.razorpay.com/v1/subscriptions/sub_OLD' => Http::response(['id' => 'sub_OLD', 'current_end' => $periodEnd]),
            'api.razorpay.com/v1/subscriptions' => Http::response(['id' => 'sub_DOWN', 'short_url' => 'https://rzp.io/i/d', 'total_count' => 12]),
        ]);
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'starter', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('data.code', 'DOWNGRADE_OVER_LIMITS')
            ->assertJsonPath('data.over_limits.0.key', 'knowledge_bases_max')
            ->assertJsonPath('message', 'Your workspace uses more than the Starter plan allows (Knowledge bases: 2 in use, 1 allowed). Remove the extra ones, then switch.');
        Http::assertNothingSent();

        // Under the limits: scheduled for the end of the paid period (Razorpay, no proration).
        $this->inTenant(fn () => KnowledgeBase::query()->first()->delete());
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'starter', 'billing_cycle' => 'monthly'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.effective', 'next_cycle')->assertJsonPath('data.subscription.plan_name', 'starter');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.razorpay.com/v1/subscriptions' && $r['plan_id'] === 'plan_S_M' && $r['start_at'] === $periodEnd);
        // Still Pro until then.
        $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertJsonPath('data.plan', 'pro');
    }

    public function test_change_to_an_unpriced_tier_is_refused(): void
    {
        $this->createTenant();
        $this->billingDetails();
        $this->subscribe('pro');
        Http::fake();

        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'enterprise', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('message', "The Enterprise plan isn't on sale yet. Contact us to get it.");
        Http::assertNothingSent();
    }

    public function test_creem_upgrade_is_immediate_and_prorated_and_downgrade_waits_for_period_end(): void
    {
        $this->sellStarter();
        $this->createTenant(['owner'], ['phone_number' => '14155550100']);
        $this->billingDetails('United States');
        $sub = $this->subscribe('starter', ['provider' => 'creem', 'currency' => 'USD', 'creem_subscription_id' => 'cs_1', 'razorpay_subscription_id' => null]);
        Http::fake([self::CREEM.'/v1/subscriptions/cs_1/upgrade' => Http::response([
            'id' => 'cs_1', 'status' => 'active', 'product' => 'prod_p_m_usd',
            'current_period_start_date' => now()->toIso8601String(), 'current_period_end_date' => now()->addMonth()->toIso8601String(),
        ])]);

        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'currency' => 'USD'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.effective', 'now')->assertJsonPath('data.subscription.plan_name', 'pro');
        Http::assertSent(fn (HttpRequest $r) => $r['product_id'] === 'prod_p_m_usd' && $r['update_behavior'] === 'proration-charge-immediately');
        $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertJsonPath('data.plan', 'pro');

        // Back down to Starter: held until the paid period ends.
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'starter', 'billing_cycle' => 'monthly', 'currency' => 'USD'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.effective', 'next_cycle');
        $this->assertSame('starter', $sub->fresh()->scheduled_plan_name);
        $this->assertSame('pro', $sub->fresh()->plan_name);
        $this->getJson('/api/v1/subscriptions/current', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.scheduled_change.plan_name', 'starter');
    }

    // ── Isolation ────────────────────────────────────────────────────────────

    public function test_tiers_and_usage_are_per_workspace(): void
    {
        $this->sellStarter();
        $this->createTenant();
        $this->subscribe('pro');
        $this->knowledgeBases(3);
        $proBusiness = $this->business->id;

        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->subscribe('starter');

        $this->getJson('/api/v1/subscriptions/tiers', $this->authHeaders())->assertOk()->assertJsonPath('data.current_plan', 'starter');
        $this->getJson('/api/v1/subscriptions/usage', $this->authHeaders())->assertOk()->assertJsonPath('data.knowledge_bases.used', 0);
        // The other workspace's knowledge bases don't count here.
        $this->postJson('/api/v1/knowledge-bases', ['name' => 'Mine'], $this->authHeaders())->assertCreated();

        $ent = app(EntitlementService::class);
        $this->assertSame('pro', $ent->currentTier($proBusiness));
        $this->assertSame([], $ent->downgradeImpact($this->business->id, 'starter')['over_limits']);
        $this->assertSame('knowledge_bases_max', $ent->downgradeImpact($proBusiness, 'starter')['over_limits'][0]['key']);
    }
}
