<?php

namespace Tests\Feature\Core;

use App\Models\BusinessUser;
use App\Models\Otp;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/** Settings › Security (2FA + recovery codes), the sign-in challenge, and Settings › Profile (self-service). */
class TwoFactorRecoveryAndProfileTest extends CoreTestCase
{
    /** Replaces the latest OTP for $purpose with a known code. */
    private function knownOtp(string $email, string $purpose, string $code = '123456'): string
    {
        Otp::where('email', strtolower($email))->where('purpose', $purpose)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        Otp::create(['email' => strtolower($email), 'purpose' => $purpose, 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(10), 'attempts' => 0]);

        return $code;
    }

    private function currentTotp(string $secret): string
    {
        $m = new \ReflectionMethod(TwoFactorService::class, 'totpAt');

        return $m->invoke(app(TwoFactorService::class), $secret, intdiv(time(), 30));
    }

    public function test_email_two_factor_issues_recovery_codes_usable_at_sign_in_and_to_disable(): void
    {
        Mail::fake();
        $this->createTenant();
        $email = $this->owner->email;

        // Enable (email): send → verify-email-otp {code} → recovery codes shown once.
        $this->api()->postJson('/api/v1/2fa/send-email-otp')->assertOk();
        $codes = $this->api()->postJson('/api/v1/2fa/verify-email-otp', ['code' => $this->knownOtp($email, 'two_factor_setup')])
            ->assertOk()->assertJsonPath('data.enabled', true)->json('data.recovery_codes');
        $this->assertCount(10, $codes);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $codes[0]);
        $this->api()->getJson('/api/v1/2fa/status')->assertOk()->assertJsonPath('data.recovery_codes_remaining', 10);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $this->business->fresh()->toArray());

        // Sign in with a recovery code (exact verify-view payload).
        $login = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Password123'])->assertOk()->assertJsonPath('data.requires_2fa', true);
        $payload = ['recovery_code' => $codes[0], 'challenge_token' => $login->json('data.challenge_token'), 'email' => $email, 'method' => 'email'];
        $this->postJson('/api/v1/auth/verify-2fa', $payload)->assertOk()->assertJsonStructure(['data' => ['token']]);
        // Single use.
        $this->postJson('/api/v1/auth/verify-2fa', $payload)->assertStatus(422);
        // Upper-case/without dash in the plain `code` field also works.
        $this->postJson('/api/v1/auth/verify-2fa', ['code' => strtoupper(str_replace('-', '', $codes[1])), 'challenge_token' => $login->json('data.challenge_token')])->assertOk();
        $this->api()->getJson('/api/v1/2fa/status')->assertJsonPath('data.recovery_codes_remaining', 8);

        // Regenerate with a recovery code: old set stops working.
        $new = $this->api()->postJson('/api/v1/2fa/recovery-codes', ['code' => $codes[2]])->assertOk()->json('data.recovery_codes');
        $this->assertCount(10, $new);
        $this->api()->postJson('/api/v1/2fa/recovery-codes', ['code' => $codes[3]])->assertStatus(422);

        // Disabling needs a code: missing / wrong → 422, emailed code → off.
        $this->api()->postJson('/api/v1/2fa/disable', [])->assertStatus(422);
        $this->api()->postJson('/api/v1/2fa/disable', ['code' => '000000'])->assertStatus(422);
        $this->assertTrue($this->business->fresh()->two_factor_enabled);
        $this->travel(2)->minutes();
        $this->api()->postJson('/api/v1/2fa/send-email-otp')->assertOk();
        $this->api()->postJson('/api/v1/2fa/disable', ['code' => $this->knownOtp($email, 'two_factor_setup', '654321')])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $b = $this->business->fresh();
        $this->assertFalse($b->two_factor_enabled);
        $this->assertNull($b->two_factor_recovery_codes);
    }

    public function test_totp_two_factor_recovery_codes_and_disable_with_recovery_code(): void
    {
        $this->createTenant();
        $setup = $this->api()->postJson('/api/v1/2fa/setup-totp')->assertOk()->json('data');
        $secret = $setup['secret'];
        // The setup screen renders the otpauth:// URI as a QR code and shows the key for manual entry.
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_url']);
        $this->assertStringContainsString('secret='.$secret, $setup['otpauth_url']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $setup['qr_code']);
        $this->assertStringContainsString('<svg', base64_decode(substr($setup['qr_code'], strlen('data:image/svg+xml;base64,'))));
        $codes = $this->api()->postJson('/api/v1/2fa/verify-totp', ['code' => $this->currentTotp($secret)])
            ->assertOk()->assertJsonPath('data.method', 'totp')->json('data.recovery_codes');
        $this->assertCount(10, $codes);

        // Regenerate with an authenticator code.
        $this->api()->postJson('/api/v1/2fa/recovery-codes', ['code' => $this->currentTotp($secret)])->assertOk()->assertJsonCount(10, 'data.recovery_codes');
        // Disable with a used-up (old) recovery code fails; with an authenticator code works.
        $this->api()->postJson('/api/v1/2fa/disable', ['code' => $codes[0]])->assertStatus(422);
        $this->api()->postJson('/api/v1/2fa/disable', ['code' => $this->currentTotp($secret)])->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_recovery_code_management_is_admin_only(): void
    {
        $this->createTenant(['operator']);
        $this->api()->postJson('/api/v1/2fa/recovery-codes', ['code' => '123456'])->assertStatus(403);
    }

    public function test_every_role_updates_their_own_profile(): void
    {
        Storage::fake('public');
        $this->createTenant(['operator']);
        $id = $this->owner->id;

        // The admin-only member endpoint is not for self-service…
        $this->api()->patchJson("/api/v1/users/{$id}", ['name' => 'Nope'])->assertStatus(403);

        // …the self endpoint is (exact profile-view payload).
        $this->api()->patchJson('/api/v1/users/me', ['name' => 'Olivia Operator', 'phone' => '+91 98765 43210'])
            ->assertOk()->assertJsonPath('data.name', 'Olivia Operator')->assertJsonPath('data.phone', '+91 98765 43210')->assertJsonPath('data.id', $id);
        $this->assertSame('+91 98765 43210', User::find($id)->phone_number);
        $this->api()->getJson('/api/v1/users/me')->assertOk()->assertJsonPath('data.name', 'Olivia Operator')->assertJsonPath('data.roles', ['operator']);

        // Clearing the phone; validation.
        $this->api()->patchJson('/api/v1/users/me', ['name' => 'Olivia Operator', 'phone' => null])->assertOk()->assertJsonPath('data.phone', null);
        $this->api()->patchJson('/api/v1/users/me', ['name' => 'O'])->assertStatus(422);
        $this->api()->patchJson('/api/v1/users/me', ['phone' => 'abc'])->assertStatus(422);

        // Photo and password also work for a non-admin.
        $this->api()->post('/api/v1/users/profile-picture', ['file' => UploadedFile::fake()->image('me.png', 64, 64)])
            ->assertOk()->assertJsonStructure(['data' => ['url']]);
        $this->api()->putJson('/api/v1/auth/change-password', [
            'current_password' => 'Password123', 'password' => 'NewPassword456', 'password_confirmation' => 'NewPassword456',
        ])->assertOk();
        $this->assertTrue(Hash::check('NewPassword456', User::find($id)->password));
        $this->assertSame(1, BusinessUser::where('user_id', $id)->count());
    }
}
