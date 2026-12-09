<?php

namespace Tests\Feature\Core;

/** First-run onboarding is stored on the business and exposed in /auth/me so the owner only sees it once. */
class OnboardingTest extends CoreTestCase
{
    public function test_owner_completes_onboarding_and_me_reports_it(): void
    {
        $this->createTenant();
        $this->api()->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.business.onboarding_completed', false)
            ->assertJsonPath('data.business.onboarding_completed_at', null);
        $this->api()->getJson('/api/v1/onboarding')->assertOk()->assertJsonPath('data.onboarding_completed', false);

        // The onboarding screen's "finish" posts an empty body.
        $done = $this->api()->postJson('/api/v1/onboarding/complete')->assertOk()
            ->assertJsonPath('data.onboarding_completed', true)->json('data.onboarding_completed_at');
        $this->assertNotNull($done);
        $this->assertNotNull($this->business->fresh()->onboarding_completed_at);

        $this->api()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.business.onboarding_completed', true);

        // Idempotent: the first completion time is kept.
        $this->travel(5)->minutes();
        $this->api()->postJson('/api/v1/onboarding/complete')->assertOk()->assertJsonPath('data.onboarding_completed_at', $done);
    }

    public function test_only_admins_can_complete_onboarding(): void
    {
        $this->createTenant(['operator']);
        $this->api()->postJson('/api/v1/onboarding/complete')->assertForbidden();
        $this->assertNull($this->business->fresh()->onboarding_completed_at);
    }
}
