<?php

namespace Tests\Feature\Growth;

use App\Models\BusinessUser;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\EntitlementService;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/** Plan limits from the subscription plan (seats, contacts, segments, campaigns, knowledge base). */
class PlanLimitsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        Mail::fake();
        Queue::fake();
        $this->seed(SubscriptionPlanSeeder::class);
    }

    /** Puts the business on the seeded monthly plan with overridden limits/features. */
    private function subscribe(array $limits = [], array $features = []): void
    {
        $plan = SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $plan->entitlements;
        $ent['limits'] = array_merge($ent['limits'], $limits);
        $ent['features'] = array_merge($ent['features'], $features);
        $plan->update(['entitlements' => $ent]);
        if (! Subscription::system()->where('business_id', $this->business->id)->exists()) {
            $this->inTenant(fn () => Subscription::create(['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay']));
        }
    }

    /** A second tenant in the same test: the test app caches the last authenticated user. */
    private function switchTenant(array $roles, array $attrs = []): void
    {
        $this->createTenant($roles, $attrs);
        $this->app['auth']->forgetGuards();
    }

    private function invite(string $email)
    {
        return $this->postJson('/api/v1/users', ['name' => 'Member', 'email' => $email, 'roles' => ['operator']], $this->authHeaders());
    }

    private function token(string $email): string
    {
        return (string) BusinessUser::where('business_id', $this->business->id)
            ->whereHas('user', fn ($q) => $q->where('email', $email))->value('invitation_token');
    }

    public function test_seat_limit_counts_owner_and_pending_invites_on_invite_reactivate_and_accept(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->subscribe(['seats_included' => 2]);

        // Owner holds seat 1; the first invite takes seat 2.
        $ravi = $this->invite('ravi@example.com')->assertCreated()->json('data.id');

        $this->invite('sita@example.com')->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', "You've reached your plan's user limit (2). Upgrade to add more team members.")
            ->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('data.feature', 'seats_included')
            ->assertJsonPath('data.limit', 2)
            ->assertJsonPath('data.used', 2);

        // Re-inviting someone who already holds a (pending) seat needs no new one.
        $this->invite('ravi@example.com')->assertCreated();

        // Disabling frees the seat; re-activating needs one back.
        $this->patchJson("/api/v1/users/{$ravi}", ['is_active' => false], $this->authHeaders())->assertOk();
        $this->invite('sita@example.com')->assertCreated();
        $this->patchJson("/api/v1/users/{$ravi}", ['is_active' => true], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED');
        $this->assertFalse((bool) BusinessUser::where('user_id', $ravi)->value('is_active'));

        // Accepting re-checks the pending seat: refused once the plan shrank below the member count.
        $token = $this->token('sita@example.com');
        $this->subscribe(['seats_included' => 1]);
        $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token, 'password' => 'Secret123'])
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')->assertJsonPath('data.limit', 1);
        $this->subscribe(['seats_included' => 2]);
        $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token, 'password' => 'Secret123'])->assertOk();
    }

    public function test_seats_unlimited_on_trial_and_unprovisioned_and_blocked_when_lapsed(): void
    {
        // Trial defaults: seats_included = null (unlimited).
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->invite('a@example.com')->assertCreated();
        $this->invite('b@example.com')->assertCreated();

        // A business with no subscription row and no trial window (created outside sign-up) = trial defaults.
        $this->switchTenant(['owner']);
        $this->invite('c@example.com')->assertCreated();

        // Lapsed trial → 402 SUBSCRIPTION_REQUIRED.
        $this->switchTenant(['owner'], ['trial_ends_at' => now()->subDay()]);
        $this->invite('d@example.com')->assertStatus(402)->assertJsonPath('data.code', 'SUBSCRIPTION_REQUIRED');
    }

    public function test_campaign_overview_uses_plan_limit_and_send_and_schedule_enforce_it(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->makeContact('919800000001');

        // Trial: campaigns_per_month is unlimited (null), not a hard-coded 15000.
        $this->getJson('/api/v1/campaigns/overview/limits', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.monthly_plan.limit', null)->assertJsonPath('data.monthly_plan.used', 0);

        $this->subscribe(['campaigns_per_month' => 1]);
        $this->getJson('/api/v1/campaigns/overview/limits', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.monthly_plan.limit', 1);

        $template = $this->makeTemplate('promo', ['components' => [['type' => 'BODY', 'text' => 'Hello']]]);
        $create = fn (string $name) => $this->postJson('/api/v1/campaigns', [
            'name' => $name, 'audience_type' => 'all_contacts', 'reach_method' => 'template', 'message_template_id' => $template->id,
        ], $this->authHeaders())->assertCreated()->json('data.id');

        $first = $create('First');
        $this->postJson("/api/v1/campaigns/{$first}/send-now", [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/campaigns/overview/limits', $this->authHeaders())->assertJsonPath('data.monthly_plan.used', 1);

        $second = $create('Second');
        $this->postJson("/api/v1/campaigns/{$second}/send-now", [], $this->authHeaders())->assertForbidden()
            ->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')->assertJsonPath('data.feature', 'campaigns_per_month')
            ->assertJsonPath('data.limit', 1)->assertJsonPath('data.used', 1);
        $this->postJson("/api/v1/campaigns/{$second}/schedule", ['scheduled_at' => now()->addHour()->toIso8601String()], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED');

        // Raising the cap lets it through.
        $this->subscribe(['campaigns_per_month' => 2]);
        $this->postJson("/api/v1/campaigns/{$second}/schedule", ['scheduled_at' => now()->addHour()->toIso8601String()], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'scheduled');
    }

    public function test_contact_limit_on_create_and_import_counts_only_new_contacts(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->subscribe(['contacts_max' => 2]);
        $this->makeContact('919800000001');

        $this->postJson('/api/v1/contacts', ['contact_no' => '9800000002', 'country_code' => '91'], $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/contacts', ['contact_no' => '9800000003', 'country_code' => '91'], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('message', "You've reached your plan's contact limit (2). Upgrade to add more.");

        // Re-importing existing contacts is never blocked; one new row is.
        $existing = [['contact_no' => '9800000001', 'country_code' => '91'], ['contact_no' => '9800000002', 'country_code' => '91']];
        $this->postJson('/api/v1/contacts/import', ['contacts' => $existing, 'update_existing' => true], $this->authHeaders())->assertOk();
        $this->postJson('/api/v1/contacts/import', ['contacts' => [...$existing, ['contact_no' => '9800000004', 'country_code' => '91']]], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('message', "Importing 1 new contacts would exceed your plan's contact limit (2). You currently have 2. Upgrade to add more.");
    }

    public function test_segment_limit_and_dynamic_segment_feature(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->subscribe(['segments_max' => 1], ['dynamic_segments' => false]);
        $contact = $this->makeContact('919800000001');

        $this->postJson('/api/v1/segments', ['name' => 'Dyn', 'type' => 'dynamic', 'filters' => []], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_UPGRADE_REQUIRED')->assertJsonPath('data.feature', 'dynamic_segments');

        $this->postJson('/api/v1/segments', ['name' => 'S1', 'type' => 'static', 'contact_ids' => [$contact->id]], $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/segments', ['name' => 'S2', 'type' => 'static', 'contact_ids' => [$contact->id]], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')->assertJsonPath('data.limit', 1);
    }

    public function test_knowledge_base_writes_need_the_feature_reads_stay_open(): void
    {
        $this->createTenant(['owner']); // unprovisioned → trial defaults
        $this->postJson('/api/v1/knowledge-bases', ['name' => 'FAQ'], $this->authHeaders())->assertCreated();

        $this->switchTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->subscribe([], ['knowledge_base' => false]);
        $this->getJson('/api/v1/knowledge-bases', $this->authHeaders())->assertOk();
        $this->postJson('/api/v1/knowledge-bases', ['name' => 'FAQ'], $this->authHeaders())
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_UPGRADE_REQUIRED')->assertJsonPath('data.feature', 'knowledge_base');
    }
}
