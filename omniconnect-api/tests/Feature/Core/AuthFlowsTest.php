<?php

namespace Tests\Feature\Core;

use App\Mail\InvitationMail;
use App\Mail\OtpMail;
use App\Models\BusinessUser;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** Forgot password, sign-up e-mail code, invitation links/resend/accept and the public capability flags. */
class AuthFlowsTest extends CoreTestCase
{
    private function sentCode(string $purpose): string
    {
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $mail) use ($purpose, &$code) {
            if ($mail->purpose === $purpose) {
                $code = $mail->code;
            }

            return $mail->purpose === $purpose;
        });

        return (string) $code;
    }

    public function test_forgot_password_sends_a_code_resets_and_signs_in(): void
    {
        Mail::fake();
        $this->createTenant();
        $email = $this->owner->email;

        // Step 1 — exactly what the forgot-password screen sends.
        $this->postJson('/api/v1/otp/send', ['email' => $email, 'purpose' => 'password_reset'])->assertOk()->assertJsonPath('success', true);
        $code = $this->sentCode('password_reset');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // A wrong code is refused and the password stays.
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/reset-password', ['email' => $email, 'otp' => $wrong, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertStatus(422)->assertJsonValidationErrors('otp');

        // Step 2 — code + new password.
        $this->postJson('/api/v1/auth/reset-password', ['email' => $email, 'otp' => $code, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertOk();
        $this->assertSame(0, $this->owner->tokens()->count(), 'Every session is signed out');

        // Step 3 — the screen signs straight in with the new password.
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Password123'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'NewPass123'])
            ->assertOk()->assertJsonPath('data.user.email', $email)->assertJsonStructure(['data' => ['token', 'user', 'business', 'roles', 'features']]);
    }

    public function test_forgot_password_does_not_reveal_unknown_emails(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/otp/send', ['email' => 'nobody@example.com', 'purpose' => 'password_reset'])->assertOk();
        Mail::assertNotSent(OtpMail::class);
    }

    public function test_sign_up_requires_the_email_code_when_enabled(): void
    {
        Mail::fake();
        config(['services.auth.signup_email_otp' => true]);
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonPath('data.signup_email_otp', true);

        $body = ['name' => 'Asha Rao', 'business_name' => 'Asha Foods', 'email' => 'asha@example.com', 'password' => 'Secret123', 'phone_number' => '+919812345678'];
        $this->postJson('/api/v1/auth/register', $body)->assertStatus(422)->assertJsonValidationErrors('otp');
        $this->assertFalse(User::where('email', 'asha@example.com')->exists());

        $this->postJson('/api/v1/otp/send', ['email' => 'asha@example.com', 'purpose' => 'email_verification'])->assertOk();
        $code = $this->sentCode('email_verification');

        $res = $this->postJson('/api/v1/auth/register', $body + ['otp' => $code]);
        $res->assertCreated()->assertJsonPath('data.user.is_email_verified', true)->assertJsonPath('data.business.name', 'Asha Foods');
        $this->assertNotEmpty($res->json('data.token'));
        $this->assertSame('+919812345678', User::where('email', 'asha@example.com')->value('phone_number'));
    }

    public function test_sign_up_works_without_a_code_when_mail_is_not_configured(): void
    {
        config(['services.auth.signup_email_otp' => null, 'mail.default' => 'log']);
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonPath('data.signup_email_otp', false);

        $this->postJson('/api/v1/auth/register', ['name' => 'Ben', 'business_name' => 'Ben Co', 'email' => 'ben@example.com', 'password' => 'Secret123'])
            ->assertCreated()->assertJsonPath('data.user.is_email_verified', false);

        config(['mail.default' => 'smtp']);
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonPath('data.signup_email_otp', true);
    }

    public function test_ai_enabled_flag_follows_the_provider_configuration(): void
    {
        $this->createTenant();
        config(['services.ai.provider' => null, 'services.anthropic.key' => null, 'services.openai.key' => null]);
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonPath('data.ai_enabled', false)->assertJsonPath('data.ai_image_enabled', false);
        $this->api()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.features.ai_enabled', false);

        config(['services.openai.key' => 'sk-test']);
        $this->app['auth']->forgetGuards();
        $this->api()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.features.ai_enabled', true);
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonPath('data.ai_enabled', true);
    }

    public function test_invitation_email_links_to_accept_invite_and_resend_issues_a_new_token(): void
    {
        Mail::fake();
        $this->createTenant();
        config(['services.frontend_url' => 'https://app.example.com']);

        $this->api()->postJson('/api/v1/users', ['name' => 'Ravi', 'email' => 'ravi@example.com', 'roles' => ['operator']])->assertCreated();
        $m = BusinessUser::where('business_id', $this->business->id)->whereNull('accepted_at')->firstOrFail();
        $first = $m->invitation_token;
        Mail::assertSent(InvitationMail::class, fn (InvitationMail $mail) => $mail->actionUrl === 'https://app.example.com/accept-invite?token='.$first);

        $res = $this->api()->postJson("/api/v1/users/{$m->user_id}/resend-invitation");
        $res->assertOk()->assertJsonPath('data.status', 'invited');
        $second = $m->fresh()->invitation_token;
        $this->assertNotSame($first, $second);
        Mail::assertSent(InvitationMail::class, fn (InvitationMail $mail) => $mail->actionUrl === 'https://app.example.com/accept-invite?token='.$second);
        $this->getJson('/api/v1/auth/invitation?token='.$first)->assertStatus(422);
        $this->getJson('/api/v1/auth/invitation?token='.$second)->assertOk()->assertJsonPath('data.email', 'ravi@example.com');

        // A joined member can't be re-invited; neither can a revoked invite.
        $this->api()->postJson("/api/v1/users/{$this->owner->id}/resend-invitation")->assertStatus(422);
        $m->update(['is_active' => false]);
        $this->api()->postJson("/api/v1/users/{$m->user_id}/resend-invitation")->assertStatus(422);
    }

    public function test_direct_add_email_links_to_signin(): void
    {
        Mail::fake();
        $this->createTenant();
        config(['services.frontend_url' => 'https://app.example.com']);

        $this->api()->postJson('/api/v1/users', ['name' => 'Direct', 'email' => 'direct@example.com', 'roles' => ['operator'], 'password' => 'Secret123'])->assertCreated();
        Mail::assertSent(InvitationMail::class, fn (InvitationMail $mail) => $mail->actionUrl === 'https://app.example.com/signin');
    }

    public function test_existing_user_accepts_invitation_without_a_password(): void
    {
        Mail::fake();
        $this->createTenant();
        $existing = User::create(['name' => 'Meera', 'email' => 'meera@example.com', 'password' => 'Secret123', 'is_email_verified' => true]);

        $this->api()->postJson('/api/v1/users', ['name' => 'Ignored', 'email' => 'meera@example.com', 'roles' => ['broadcast_manager']])->assertCreated();
        $token = BusinessUser::where('business_id', $this->business->id)->where('user_id', $existing->id)->value('invitation_token');

        $this->getJson('/api/v1/auth/invitation?token='.$token)->assertOk()->assertJsonPath('data.user_exists', true);

        // The page sends only the token for an existing account.
        $res = $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token]);
        $res->assertOk()
            ->assertJsonPath('data.user.id', $existing->id)
            ->assertJsonPath('data.user.name', 'Meera')
            ->assertJsonPath('data.business.id', $this->business->id)
            ->assertJsonPath('data.roles', ['broadcast_manager']);
        $this->assertNotEmpty($res->json('data.token'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Secret123', $existing->fresh()->password), 'Password untouched');
        $this->assertNotNull(BusinessUser::where('business_id', $this->business->id)->where('user_id', $existing->id)->value('accepted_at'));

        // Their own password still signs them in.
        $this->postJson('/api/v1/auth/login', ['email' => 'meera@example.com', 'password' => 'Secret123'])->assertOk();
    }

    public function test_disabled_existing_account_is_not_reenabled_by_an_invitation(): void
    {
        Mail::fake();
        $this->createTenant();
        $existing = User::create(['name' => 'Off', 'email' => 'off@example.com', 'password' => 'Secret123']);
        $existing->forceFill(['is_active' => false])->save();
        $this->api()->postJson('/api/v1/users', ['name' => 'Off', 'email' => 'off@example.com', 'roles' => ['operator']])->assertCreated();
        $token = BusinessUser::where('user_id', $existing->id)->value('invitation_token');

        $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token])->assertForbidden();
        $this->assertFalse((bool) $existing->fresh()->is_active);
    }
}
