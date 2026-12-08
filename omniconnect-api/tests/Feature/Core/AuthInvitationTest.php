<?php

namespace Tests\Feature\Core;

use App\Mail\InvitationMail;
use App\Models\BusinessUser;
use Illuminate\Support\Facades\Mail;

class AuthInvitationTest extends CoreTestCase
{
    public function test_admin_invites_member_who_accepts_and_signs_in(): void
    {
        Mail::fake();
        $this->createTenant();

        $res = $this->api()->postJson('/api/v1/users', ['name' => 'Ravi', 'email' => 'ravi@example.com', 'roles' => ['operator']]);
        $res->assertCreated()->assertJsonPath('data.status', 'invited')->assertJsonPath('data.roles', ['operator']);
        Mail::assertSent(InvitationMail::class);

        $token = BusinessUser::where('business_id', $this->business->id)->whereNull('accepted_at')->value('invitation_token');
        $this->assertNotEmpty($token);

        $this->getJson('/api/v1/auth/invitation?token='.$token)
            ->assertOk()
            ->assertJsonPath('data.email', 'ravi@example.com')
            ->assertJsonPath('data.business_name', 'Core Biz')
            ->assertJsonPath('data.inviter_name', 'Owner')
            ->assertJsonPath('data.user_exists', false);

        $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token])->assertStatus(422); // password required for new users

        $accept = $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token, 'password' => 'Secret123', 'name' => 'Ravi K']);
        $accept->assertOk()->assertJsonPath('data.user.name', 'Ravi K')->assertJsonPath('data.roles', ['operator']);
        $this->assertNotEmpty($accept->json('data.token'));

        // Token is single-use.
        $this->getJson('/api/v1/auth/invitation?token='.$token)->assertStatus(422);

        $this->api()->getJson('/api/v1/users')->assertOk()->assertJsonPath('pagination.total', 2);

        // The new operator cannot manage users (reset the cached guard user between tokens).
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$accept->json('data.token')])
            ->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'roles' => ['operator']])
            ->assertForbidden();
    }

    public function test_owner_role_cannot_be_assigned_and_owner_cannot_be_removed(): void
    {
        Mail::fake();
        $this->createTenant();
        $this->api()->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@example.com', 'roles' => ['owner']])->assertStatus(422);
        $this->api()->deleteJson('/api/v1/users/'.$this->owner->id)->assertStatus(422);
    }

    public function test_social_sign_in_fails_cleanly_when_not_configured(): void
    {
        config(['services.google.client_id' => null, 'services.apple.client_id' => null]);
        $this->postJson('/api/v1/auth/google', ['credential' => 'x'])->assertStatus(503)->assertJsonPath('success', false);
        $this->postJson('/api/v1/auth/apple', ['id_token' => 'x'])->assertStatus(503);
    }

    public function test_login_exposes_ui_keys_account_selection_and_two_factor_aliases(): void
    {
        Mail::fake();
        $this->createTenant();
        $email = $this->owner->email;

        // Single business: no picker.
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Password123'])
            ->assertOk()->assertJsonPath('data.requires_2fa', false)->assertJsonPath('data.requires_account_selection', false);

        // Second business: picker offered unless one is requested.
        $second = \App\Models\Business::create(['name' => 'Second Biz', 'owner_user_id' => $this->owner->id, 'timezone' => 'UTC']);
        BusinessUser::create(['business_id' => $second->id, 'user_id' => $this->owner->id, 'roles' => ['owner'], 'accepted_at' => now()]);
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Password123'])
            ->assertOk()->assertJsonPath('data.requires_account_selection', true)->assertJsonCount(2, 'data.accounts');
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Password123', 'business_id' => $second->id])
            ->assertOk()->assertJsonPath('data.requires_account_selection', false);

        // Two-step verification: both key styles, and challenge_token accepted as an alias.
        $this->business->update(['two_factor_enabled' => true, 'two_factor_method' => 'email']);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Password123', 'business_id' => $this->business->id])
            ->assertOk()->assertJsonPath('data.requires_2fa', true)->assertJsonPath('data.two_factor_method', 'email')->assertJsonPath('data.method', 'email');
        $this->assertSame($login->json('data.challenge'), $login->json('data.challenge_token'));
        $this->travel(2)->minutes(); // past the OTP resend cooldown
        $this->postJson('/api/v1/auth/resend-2fa-email', ['challenge_token' => $login->json('data.challenge_token')])->assertOk();
        $this->postJson('/api/v1/auth/verify-2fa', ['challenge_token' => $login->json('data.challenge_token'), 'code' => '000000'])->assertStatus(422);
        $this->postJson('/api/v1/auth/verify-2fa', ['code' => '000000'])->assertStatus(422)->assertJsonValidationErrors(['challenge']);
    }

    public function test_broadcasting_auth_requires_a_token(): void
    {
        $this->createTenant();
        $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-business.'.$this->business->id])->assertUnauthorized();
        $this->api()->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-business.'.$this->business->id])->assertOk();
    }
}
