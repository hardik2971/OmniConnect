<?php

namespace Tests\Feature\Core;

use App\Models\BusinessUser;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Support\Tenant;

/** "Available to take calls" decides who is rung for an inbound call; "call_sound" drives the browser ringtone. */
class CallAvailabilityTest extends CoreTestCase
{
    private function member(string $name, array $roles): User
    {
        $u = User::create(['name' => $name, 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $u->id, 'roles' => $roles, 'accepted_at' => now()]);

        return $u;
    }

    public function test_call_settings_are_saved_and_exposed_on_calling_permissions(): void
    {
        $this->createTenant();
        // Defaults: available, ringtone on.
        $this->api()->getJson('/api/v1/calling/permissions')->assertOk()
            ->assertJsonPath('data.can_answer_calls', true)
            ->assertJsonPath('data.available_to_take_calls', true)
            ->assertJsonPath('data.call_sound', true);

        // The exact body the Notifications settings page sends.
        $this->api()->patchJson('/api/v1/notification-preferences', ['available_to_take_calls' => false, 'call_sound' => false])->assertOk()
            ->assertJsonPath('data.available_to_take_calls', false)
            ->assertJsonPath('data.call_sound', false);

        $this->api()->getJson('/api/v1/calling/permissions')->assertOk()
            ->assertJsonPath('data.available_to_take_calls', false)
            ->assertJsonPath('data.call_sound', false);
    }

    public function test_only_available_members_are_rung_for_an_inbound_call(): void
    {
        $this->createTenant();
        $available = $this->member('Ava', ['operator']);
        $away = $this->member('Ben', ['operator']);
        $viewer = $this->member('Cy', ['dashboard_viewer']);
        Tenant::run($this->business->id, function () use ($away) {
            NotificationPreference::create(['user_id' => $away->id, 'available_to_take_calls' => false]);
            NotificationPreference::create(['user_id' => $this->owner->id, 'available_to_take_calls' => false]);
        });

        $this->api()->postJson('/api/v1/calling/_simulate/incoming', ['phone' => '919876543210'])->assertCreated();

        $rung = Tenant::run($this->business->id, fn () => Notification::where('type', 'call')->pluck('user_id')->all());
        $this->assertSame([$available->id], array_values(array_unique($rung)));
        $this->assertNotContains($away->id, $rung);
        $this->assertNotContains($viewer->id, $rung);
        $this->assertNotContains($this->owner->id, $rung);
    }
}
