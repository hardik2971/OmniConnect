<?php

namespace Tests\Feature\Growth\Billing;

use App\Models\BillingDetail;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Services\Subscriptions\EntitlementService;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * The exact payloads and response shapes the Customer Platform billing screens use
 * (Your plan, Switch plan, Billing details, Payments & invoices, Meta charges).
 */
class BillingScreensContractTest extends GrowthTestCase
{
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

    /** Billing details form body: trimmed strings, blanks sent as null. */
    private function saveDetails(string $country = 'India'): void
    {
        $this->putJson('/api/v1/billing/details', [
            'company_name' => 'Acme Pvt Ltd',
            'tax_id' => $country === 'India' ? '24ABCDE1234F1Z5' : null,
            'address_line1' => '1 Ring Road',
            'address_line2' => null,
            'address_line3' => null,
            'city' => 'Surat',
            'state' => 'Gujarat',
            'zip' => '395001',
            'country' => $country,
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.company_name', 'Acme Pvt Ltd');
    }

    private function liveSubscription(array $attrs): Subscription
    {
        return $this->inTenant(fn () => Subscription::create($attrs + [
            'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay', 'currency' => 'INR',
            'current_start' => now()->subDays(10), 'current_end' => now()->addDays(20), 'charge_at' => now()->addDays(20), 'total_count' => 12,
        ]));
    }

    public function test_plans_carry_names_prices_cycles_and_currencies(): void
    {
        $rows = $this->getJson('/api/v1/subscriptions/plans')->assertOk()->json('data');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            foreach (['plan_name', 'billing_cycle', 'display_name', 'amount', 'amount_usd_cents', 'amount_eur_cents', 'feature_highlights'] as $key) {
                $this->assertArrayHasKey($key, $row);
            }
            $this->assertSame('pro', $row['plan_name']);
            $this->assertNotEmpty($row['feature_highlights'][0]['label']);
        }
        $this->assertSame(['monthly', 'annual'], array_column($rows, 'billing_cycle'));
        $this->assertSame([100000, 1000000], array_column($rows, 'amount')); // INR paise
        $this->assertSame([1099, 10900], array_column($rows, 'amount_usd_cents'));
        $this->assertSame([999, 9900], array_column($rows, 'amount_eur_cents'));
    }

    public function test_billing_details_form_round_trip(): void
    {
        $this->createTenant();
        $this->getJson('/api/v1/billing/details', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.billing_info', null)
            ->assertJsonPath('data.checkout_provider', 'razorpay')
            ->assertJsonStructure(['data' => ['contact' => ['name', 'email', 'phone_number'], 'checkout_currency']]);

        $this->saveDetails();
        $this->getJson('/api/v1/billing/details', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.billing_info.zip', '395001')
            ->assertJsonPath('data.billing_info.address_line2', null)
            ->assertJsonPath('data.billing_info.tax_id', '24ABCDE1234F1Z5');
    }

    public function test_subscribe_with_plan_name_and_annual_and_yearly_alias(): void
    {
        $this->createTenant();
        $this->saveDetails();
        Http::fake([
            'api.razorpay.com/v1/subscriptions' => Http::sequence()
                ->push(['id' => 'sub_NEW', 'short_url' => 'https://rzp.io/i/new', 'total_count' => 5])
                ->push(['id' => 'sub_NEW2', 'short_url' => 'https://rzp.io/i/new2', 'total_count' => 5]),
            'api.razorpay.com/v1/subscriptions/*/cancel' => Http::response(['status' => 'cancelled']),
        ]);

        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'annual'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.subscription.razorpay_subscription_id', 'sub_NEW')
            ->assertJsonPath('data.subscription.billing_cycle', 'annual')
            ->assertJsonPath('data.razorpay_key_id', 'rzp_test_key')
            ->assertJsonPath('data.short_url', 'https://rzp.io/i/new');
        Http::assertSent(fn (Request $r) => $r['plan_id'] === 'plan_A');

        // Legacy "yearly" is normalised to "annual"; the old plan_id body is refused.
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'yearly'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.subscription.billing_cycle', 'annual');
        $this->postJson('/api/v1/subscriptions', ['plan_id' => 'x', 'billing_cycle' => 'monthly'], $this->authHeaders())->assertStatus(422)
            ->assertJsonValidationErrors('plan_name');
    }

    public function test_razorpay_switch_starts_at_period_end_without_proration(): void
    {
        $this->createTenant();
        $this->saveDetails();
        $old = $this->liveSubscription(['razorpay_subscription_id' => 'sub_OLD']);
        $periodEnd = now()->addDays(20)->startOfMinute()->timestamp;
        Http::fake([
            'api.razorpay.com/v1/subscriptions/sub_OLD' => Http::response(['id' => 'sub_OLD', 'current_end' => $periodEnd]),
            'api.razorpay.com/v1/subscriptions' => Http::response(['id' => 'sub_SWITCH', 'short_url' => 'https://rzp.io/i/sw', 'total_count' => 5]),
            'api.razorpay.com/v1/subscriptions/*/cancel' => Http::response(['status' => 'cancelled']),
        ]);

        // Front sends { plan_name, billing_cycle } (no currency for Razorpay).
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.subscription.razorpay_subscription_id', 'sub_SWITCH')
            ->assertJsonPath('data.razorpay_key_id', 'rzp_test_key');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['plan_id'] === 'plan_A' && (int) $r['start_at'] === $periodEnd);

        // Your plan: the switch is shown as pending payment authorisation; the old plan is untouched.
        $current = $this->getJson('/api/v1/subscriptions/current', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.id', $old->id)
            ->assertJsonPath('data.plan_name', 'pro')
            ->assertJsonPath('data.billing_cycle', 'monthly')
            ->assertJsonPath('data.provider', 'razorpay')
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.cancel_at_cycle_end', false)
            ->assertJsonPath('data.pending_change.billing_cycle', 'annual')
            ->assertJsonPath('data.pending_change.short_url', 'https://rzp.io/i/sw')
            ->json('data');
        $this->assertNotNull($current['current_end']);
        $this->assertArrayHasKey('scheduled_change', $current);

        // Discard the pending switch.
        $this->postJson('/api/v1/subscriptions/change/cancel', [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/subscriptions/current', $this->authHeaders())->assertOk()->assertJsonPath('data.pending_change', null);
    }

    public function test_yearly_to_monthly_is_refused(): void
    {
        $this->createTenant();
        $this->saveDetails();
        $this->liveSubscription(['billing_cycle' => 'annual', 'razorpay_subscription_id' => 'sub_Y']);
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(400);
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual'], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'You are already on this plan.');
    }

    public function test_creem_switch_is_scheduled_for_period_end(): void
    {
        $this->createTenant();
        $this->saveDetails('Germany');
        $sub = $this->liveSubscription(['provider' => 'creem', 'currency' => 'EUR', 'creem_subscription_id' => 'cs_1']);

        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual', 'currency' => 'EUR'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.short_url', null);
        $this->getJson('/api/v1/subscriptions/current', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.scheduled_change.billing_cycle', 'annual')
            ->assertJsonPath('data.scheduled_change.starts_at', $sub->fresh()->current_end->toIso8601String());

        // The currency of a live plan can't change.
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual', 'currency' => 'USD'], $this->authHeaders())
            ->assertStatus(400);
    }

    public function test_payments_list_has_dates_plan_and_amounts(): void
    {
        $this->createTenant();
        $sub = $this->liveSubscription(['razorpay_subscription_id' => 'sub_P']);
        $this->inTenant(fn () => SubscriptionPayment::create([
            'subscription_id' => $sub->id, 'razorpay_payment_id' => 'pay_1', 'amount' => 118000, 'currency' => 'INR',
            'status' => 'paid', 'payment_date' => now()->subDays(10),
        ]));

        $this->getJson('/api/v1/subscriptions/payments?page=1&per_page=20', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.amount', 118000)
            ->assertJsonPath('data.0.currency', 'INR')
            ->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('data.0.plan_name', 'pro')
            ->assertJsonPath('data.0.billing_cycle', 'monthly')
            ->assertJsonPath('data.0.provider', 'razorpay')
            ->assertJsonStructure(['data' => [['id', 'payment_date', 'created_at']]]);
    }

    public function test_meta_charges_have_a_row_per_date(): void
    {
        $this->createTenant(['owner'], ['waba_id' => null]);
        $to = now()->setTimezone('Asia/Kolkata')->toDateString();
        $from = now()->setTimezone('Asia/Kolkata')->subDays(6)->toDateString();

        $res = $this->getJson("/api/v1/billing/charges?from_date={$from}&to_date={$to}", $this->authHeaders())->assertOk()
            ->assertJsonPath('data.from_date', $from)
            ->assertJsonStructure(['data' => ['source', 'currency', 'cost_available', 'timezone', 'totals' => ['volume', 'paid_volume', 'free_volume', 'cost'], 'by_category', 'daily' => [['date', 'volume']]]]);
        $this->assertSame($from, $res->json('data.daily.0.date'));
        $this->assertCount(7, $res->json('data.daily'));

        // The old list call (no dates) is a validation error, not a list.
        $this->getJson('/api/v1/billing/charges?page=1&per_page=20', $this->authHeaders())->assertStatus(422);
    }
}
