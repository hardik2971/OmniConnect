<?php

namespace Tests\Feature\Growth\Crm;

use App\Models\Appointment;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\User;
use App\Services\Settings\InboxSettingsService;
use Illuminate\Support\Carbon;
use Tests\Feature\Growth\GrowthTestCase;

class SchedulingTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Sunday 3 January 2027, 12:00 in Kolkata (the test workspace's timezone).
        Carbon::setTestNow('2027-01-03 06:30:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $name, array $attrs = []): array
    {
        return $this->postJson('/api/v1/staff', ['name' => $name] + $attrs + ['working_hours' => $this->hours('10:00', '12:00')], $this->authHeaders())
            ->assertCreated()->json('data');
    }

    /** Monday to Friday; the weekend is off. */
    private function hours(string $start, string $end): array
    {
        return array_map(fn ($d) => ['day' => $d, 'enabled' => true, 'start' => $start, 'end' => $end], ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
    }

    private function link(array $staffIds, array $attrs = []): array
    {
        return $this->postJson('/api/v1/scheduling-links', $attrs + ['name' => 'Product demo', 'duration_minutes' => 30, 'staff_ids' => $staffIds], $this->authHeaders())
            ->assertCreated()->json('data');
    }

    private function slots(array $link, string $from, ?string $to = null, string $tz = 'Asia/Kolkata'): array
    {
        return $this->getJson("/api/v1/booking/{$link['slug']}/slots?from={$from}&to=".($to ?? $from).'&timezone='.urlencode($tz))->assertOk()->json('data.days');
    }

    private function book(array $link, string $startsAt, string $phone = '9876543210')
    {
        return $this->postJson("/api/v1/booking/{$link['slug']}", ['starts_at' => $startsAt, 'name' => 'Visitor', 'country_code' => '91', 'phone' => $phone]);
    }

    public function test_staff_crud_and_rules(): void
    {
        $this->createTenant();
        $s = $this->staff('Sarah', ['designation' => 'Consultant', 'email' => 'sarah@example.com', 'user_id' => $this->user->id]);
        $this->assertSame(5, $s['days_per_week']);
        $this->assertCount(7, $s['working_hours']);
        $this->postJson('/api/v1/staff', ['name' => 'Twin', 'user_id' => $this->user->id], $this->authHeaders())->assertStatus(422);

        $this->patchJson("/api/v1/staff/{$s['id']}", ['is_active' => false], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.designation', 'Consultant')->assertJsonPath('data.days_per_week', 5);
        $this->getJson('/api/v1/staff?status=active', $this->authHeaders())->assertJsonPath('pagination.total', 0);
        $this->getJson('/api/v1/staff?search=consult', $this->authHeaders())->assertJsonPath('pagination.total', 1);
        $this->deleteJson("/api/v1/staff/{$s['id']}", [], $this->authHeaders())->assertOk();

        $this->createTenant(['operator']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/staff', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 0);
        $this->postJson('/api/v1/staff', ['name' => 'X'], $this->authHeaders())->assertForbidden();
    }

    public function test_free_slots_follow_hours_notice_and_timezone(): void
    {
        $this->createTenant();
        $link = $this->link([$this->staff('Sarah')['id']], ['min_notice_minutes' => 0]);

        // Sunday is off; Monday 10:00–12:00 in Kolkata is 04:30–06:30 UTC.
        $days = $this->slots($link, '2027-01-03', '2027-01-04');
        $this->assertSame(['2027-01-04'], array_keys($days));
        $this->assertSame(['2027-01-04T04:30:00Z', '2027-01-04T05:00:00Z', '2027-01-04T05:30:00Z', '2027-01-04T06:00:00Z'], $days['2027-01-04']);

        // In Los Angeles those times are still Sunday.
        $this->assertSame(['2027-01-03'], array_keys($this->slots($link, '2027-01-03', null, 'America/Los_Angeles')));

        $this->patchJson("/api/v1/scheduling-links/{$link['id']}", ['min_notice_minutes' => 60 * 23], $this->authHeaders())->assertOk();
        $this->assertSame(['2027-01-04T05:30:00Z', '2027-01-04T06:00:00Z'], $this->slots($link, '2027-01-04')['2027-01-04']);
        $this->patchJson("/api/v1/scheduling-links/{$link['id']}", ['max_days_ahead' => 2], $this->authHeaders())->assertOk();
        $this->assertSame([], $this->slots($link, '2027-01-06', '2027-01-20'));
    }

    public function test_night_shift_runs_past_midnight(): void
    {
        $this->createTenant();
        $s = $this->staff('Night', ['working_hours' => [['day' => 'monday', 'enabled' => true, 'start' => '23:00', 'end' => '01:00']]
            + array_map(fn ($d) => ['day' => $d, 'enabled' => false, 'start' => '09:00', 'end' => '17:00'], [1 => 'tuesday', 2 => 'wednesday', 3 => 'thursday', 4 => 'friday'])]);
        $days = $this->slots($this->link([$s['id']], ['duration_minutes' => 60]), '2027-01-04', '2027-01-05');
        $this->assertSame(['2027-01-04' => ['2027-01-04T17:30:00Z'], '2027-01-05' => ['2027-01-04T18:30:00Z']], $days);
    }

    public function test_public_booking_takes_the_slot_once(): void
    {
        $this->createTenant();
        $link = $this->link([$this->staff('Sarah')['id']], ['buffer_minutes' => 15]);
        $this->getJson("/api/v1/booking/{$link['slug']}")->assertOk()->assertJsonPath('data.business_name', 'Test Biz')->assertJsonMissingPath('data.staff');

        $this->book($link, '2027-01-04T05:00:00Z')->assertCreated()->assertJsonPath('data.staff_name', 'Sarah')->assertJsonMissingPath('data.contact_id');
        $this->book($link, '2027-01-04T05:00:00Z', '9876543211')->assertStatus(422);
        // 05:00–05:30 plus 15 minutes of buffer blocks 05:30; a 04:30 booking would need 05:00–05:15 for its own buffer.
        $this->assertSame(['2027-01-04T06:00:00Z'], $this->slots($link, '2027-01-04')['2027-01-04']);

        $this->book($link, '2027-01-04T05:10:00Z')->assertStatus(422);  // not a slot
        $this->book($link, '2027-01-03T05:00:00Z')->assertStatus(422);  // past
        $this->book($link, '2027-01-04T12:00:00Z')->assertStatus(422);  // outside hours
        $this->book($link, '2027-01-04T06:00:00Z', '12')->assertStatus(422); // invalid number

        $contact = $this->inTenant(fn () => Contact::where('wa_id', '919876543210')->first());
        $this->assertSame('Booking page', $contact->source);
        $this->assertSame(1, $this->inTenant(fn () => Contact::count()));
        $this->assertSame('appointment', collect(self::$sent)->firstWhere(0, 'notify')[3]);
    }

    public function test_public_booking_never_changes_an_existing_contact(): void
    {
        $this->createTenant();
        $this->makeContact('919876543210', ['name' => 'Real name', 'email' => 'real@example.com']);
        $link = $this->link([$this->staff('Sarah')['id']]);
        $body = $this->book($link, '2027-01-04T05:00:00Z')->assertCreated()->getContent();
        $this->assertStringNotContainsString('Real name', $body);
        $this->assertSame('Real name', $this->inTenant(fn () => Contact::first()->name));

        $this->patchJson("/api/v1/scheduling-links/{$link['id']}", ['is_active' => false], $this->authHeaders())->assertOk();
        $this->getJson("/api/v1/booking/{$link['slug']}")->assertNotFound();
        $this->getJson('/api/v1/booking/nope')->assertNotFound();
    }

    public function test_two_staff_share_bookings_and_both_can_be_taken(): void
    {
        $this->createTenant();
        $link = $this->link([$this->staff('Asha')['id'], $this->staff('Ben')['id']]);
        $this->book($link, '2027-01-04T05:00:00Z', '9876543210')->assertJsonPath('data.staff_name', 'Asha');
        $this->book($link, '2027-01-04T05:00:00Z', '9876543211')->assertJsonPath('data.staff_name', 'Ben');
        $this->book($link, '2027-01-04T05:00:00Z', '9876543212')->assertStatus(422);
    }

    public function test_manual_booking_moving_and_statuses(): void
    {
        $this->createTenant();
        $contact = $this->makeContact();
        $new = fn (array $attrs) => $this->postJson('/api/v1/appointments', ['contact_id' => $contact->id] + $attrs, $this->authHeaders());

        // Without a staff directory the appointment stays unassigned.
        $new(['starts_at' => '2027-01-05T09:00:00+05:30'])->assertCreated()->assertJsonPath('data.staff_member_id', null)
            ->assertJsonPath('data.starts_at', '2027-01-05T03:30:00Z')->assertJsonPath('data.ends_at', '2027-01-05T04:00:00Z');

        $asha = $this->staff('Asha');
        $mine = $this->staff('Me', ['user_id' => $this->user->id]);
        $first = $new(['starts_at' => '2027-01-05T10:00:00Z'])->assertCreated()->assertJsonPath('data.staff_member_id', $mine['id'])->json('data');
        $new(['starts_at' => '2027-01-05T10:15:00Z'])->assertCreated()->assertJsonPath('data.staff_member_id', $asha['id']);
        $new(['starts_at' => '2027-01-05T10:10:00Z'])->assertStatus(422); // nobody free
        $new(['starts_at' => '2027-01-05T10:20:00Z', 'staff_member_id' => $mine['id']])->assertStatus(422);
        $second = $new(['starts_at' => '2027-01-05T10:30:00Z', 'staff_member_id' => $mine['id']])->assertCreated()->json('data'); // back to back is fine
        $new(['starts_at' => '2027-01-01T10:00:00Z'])->assertStatus(422); // past

        $patch = fn (string $id, array $attrs) => $this->patchJson("/api/v1/appointments/{$id}", $attrs, $this->authHeaders());
        $patch($second['id'], ['starts_at' => '2027-01-05T10:10:00Z'])->assertStatus(422);
        $patch($first['id'], ['status' => 'cancelled'])->assertOk();
        $patch($second['id'], ['starts_at' => '2027-01-05T10:10:00Z'])->assertOk()->assertJsonPath('data.ends_at', '2027-01-05T10:40:00Z');
        $patch($first['id'], ['status' => 'scheduled'])->assertStatus(422); // its time has been taken
        $patch($first['id'], ['starts_at' => '2027-01-07T10:00:00Z'])->assertStatus(422); // cancelled
        $patch($second['id'], ['status' => 'no_show', 'notes' => 'Called twice'])->assertOk()->assertJsonPath('data.notes', 'Called twice');

        $this->getJson('/api/v1/appointments?from=2027-01-05&to=2027-01-05&status=scheduled', $this->authHeaders())->assertJsonPath('pagination.total', 2);
        $this->deleteJson("/api/v1/staff/{$asha['id']}", [], $this->authHeaders())->assertStatus(422); // upcoming appointment
    }

    public function test_appointments_are_tenant_scoped_and_masked(): void
    {
        $this->createTenant();
        $foreign = $this->makeContact();
        $link = $this->link([$this->staff('Sarah')['id']]);
        $id = $this->postJson('/api/v1/appointments', ['contact_id' => $foreign->id, 'starts_at' => '2027-01-05T10:00:00Z'], $this->authHeaders())->json('data.id');

        $this->createTenant(['operator'], ['phone_masking_enabled' => true]);
        $this->app['auth']->forgetGuards();
        $own = $this->makeContact('919800000009');
        $this->patchJson("/api/v1/appointments/{$id}", ['status' => 'cancelled'], $this->authHeaders())->assertNotFound();
        $this->postJson('/api/v1/appointments', ['contact_id' => $foreign->id, 'starts_at' => '2027-01-05T10:00:00Z'], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/v1/appointments', ['contact_id' => $own->id, 'scheduling_link_id' => $link['id'], 'starts_at' => '2027-01-05T10:00:00Z'], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/v1/appointments', ['contact_id' => $own->id, 'starts_at' => '2027-01-05T10:00:00Z'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.contact_phone', '*********0009');
        $this->assertSame(2, Appointment::withoutGlobalScopes()->count());
    }

    public function test_inactive_staff_are_not_handed_chats(): void
    {
        $this->createTenant();
        $other = User::create(['name' => 'Two', 'email' => 'two@example.com', 'password' => 'Password123']);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $other->id, 'roles' => ['operator'], 'accepted_at' => now()]);
        $this->staff('Me', ['user_id' => $this->user->id, 'is_active' => false]);

        $pick = $this->inTenant(fn () => app(InboxSettingsService::class)->pickAgent($this->business->id, null, ['auto_assign_mode' => 'round_robin', 'max_open_per_agent' => 0]));
        $this->assertSame($other->id, $pick);
    }
}
