<?php

namespace Tests\Feature\Core;

use App\Mail\EmailChangedMail;
use App\Mail\OtpMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** A person changes their own sign-in email: password, a code to the new address, a notice to the old one. */
class ChangeEmailTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->createTenant();
    }

    private function codeSentTo(string $email): string
    {
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use ($email, &$code) {
            if ($m->purpose === 'email_change' && $m->hasTo($email)) {
                $code = $m->code;
            }

            return $code !== null;
        });

        return (string) $code;
    }

    public function test_the_email_changes_after_the_code_from_the_new_address(): void
    {
        $old = $this->owner->email;
        $other = $this->owner->createToken('phone')->plainTextToken;

        $this->api()->postJson('/api/v1/auth/change-email', ['email' => ' New.Me@Example.com ', 'current_password' => 'Password123'])
            ->assertOk()->assertJsonPath('data.email', 'new.me@example.com');
        $code = $this->codeSentTo('new.me@example.com');
        $this->assertSame($old, $this->owner->fresh()->email, 'Nothing changes before the code');
        Mail::assertNotSent(OtpMail::class, fn (OtpMail $m) => $m->hasTo($old));

        $this->api()->postJson('/api/v1/auth/change-email/confirm', ['otp' => $code])->assertOk()->assertJsonPath('data.email', 'new.me@example.com');
        $user = $this->owner->fresh();
        $this->assertSame('new.me@example.com', $user->email);
        $this->assertTrue((bool) $user->is_email_verified);
        Mail::assertSent(EmailChangedMail::class, fn (EmailChangedMail $m) => $m->hasTo($old) && $m->newEmail === 'new.me@example.com');

        // The code works once; other sessions keep working; the new address signs in, the old one doesn't.
        $this->api()->postJson('/api/v1/auth/change-email/confirm', ['otp' => $code])->assertStatus(422)->assertJsonValidationErrors('otp');
        $this->withHeaders(['Authorization' => 'Bearer '.$other])->getJson('/api/v1/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson('/api/v1/auth/login', ['email' => $old, 'password' => 'Password123'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'new.me@example.com', 'password' => 'Password123'])->assertOk();
    }

    public function test_a_wrong_password_sends_no_code(): void
    {
        $this->api()->postJson('/api/v1/auth/change-email', ['email' => 'new@example.com', 'current_password' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        Mail::assertNothingSent();
    }

    public function test_an_email_in_use_or_the_same_email_is_refused(): void
    {
        User::create(['name' => 'Taken', 'email' => 'taken@example.com', 'password' => 'Password123']);
        $this->api()->postJson('/api/v1/auth/change-email', ['email' => 'TAKEN@example.com', 'current_password' => 'Password123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->api()->postJson('/api/v1/auth/change-email', ['email' => strtoupper($this->owner->email), 'current_password' => 'Password123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        Mail::assertNothingSent();
    }

    public function test_the_address_is_taken_while_the_code_was_on_its_way(): void
    {
        $this->api()->postJson('/api/v1/auth/change-email', ['email' => 'race@example.com', 'current_password' => 'Password123'])->assertOk();
        $code = $this->codeSentTo('race@example.com');
        User::create(['name' => 'Quick', 'email' => 'race@example.com', 'password' => 'Password123']);

        $this->api()->postJson('/api/v1/auth/change-email/confirm', ['otp' => $code])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertNotSame('race@example.com', $this->owner->fresh()->email);
    }

    public function test_a_wrong_or_expired_code_changes_nothing(): void
    {
        $old = $this->owner->email;
        $this->api()->postJson('/api/v1/auth/change-email/confirm', ['otp' => '123456'])->assertStatus(422)->assertJsonValidationErrors('otp');

        $this->api()->postJson('/api/v1/auth/change-email', ['email' => 'later@example.com', 'current_password' => 'Password123'])->assertOk();
        $code = $this->codeSentTo('later@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->api()->postJson('/api/v1/auth/change-email/confirm', ['otp' => $wrong])->assertStatus(422)->assertJsonValidationErrors('otp');

        $this->travel(11)->minutes();
        $this->api()->postJson('/api/v1/auth/change-email/confirm', ['otp' => $code])->assertStatus(422)->assertJsonValidationErrors('otp');
        $this->assertSame($old, $this->owner->fresh()->email);
        Mail::assertNotSent(EmailChangedMail::class);
    }

    public function test_a_code_only_works_for_the_person_who_asked(): void
    {
        $this->api()->postJson('/api/v1/auth/change-email', ['email' => 'mine@example.com', 'current_password' => 'Password123'])->assertOk();
        $code = $this->codeSentTo('mine@example.com');

        $someone = User::create(['name' => 'Someone', 'email' => 'someone@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$someone->createToken('t')->plainTextToken])
            ->postJson('/api/v1/auth/change-email/confirm', ['otp' => $code])->assertStatus(422);
        $this->assertSame('someone@example.com', $someone->fresh()->email);
    }

    public function test_signing_in_is_required(): void
    {
        $this->postJson('/api/v1/auth/change-email', ['email' => 'x@example.com', 'current_password' => 'Password123'])->assertUnauthorized();
    }
}
