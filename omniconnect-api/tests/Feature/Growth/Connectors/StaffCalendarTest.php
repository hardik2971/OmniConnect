<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\Appointment;
use App\Models\ConnectedAccount;
use App\Models\StaffMember;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/** Each staff member can have their own Google calendar, reached through the workspace's one Google connection. */
class StaffCalendarTest extends GrowthTestCase
{
    private const CAL = 'ravi@acme.test';

    private array $calls = [];

    /** @var callable */
    private $answer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'g', 'services.google.client_secret' => 's']);
        Http::preventStrayRequests();
        $this->answer = fn () => Http::response([]);
        Http::fake(function ($r) {
            $this->calls[] = ['method' => $r->method(), 'url' => $r->url(), 'data' => $r->data()];

            return ($this->answer)($r, strtok($r->url(), '?'));
        });
    }

    private function connectGoogle(array $settings = []): ConnectedAccount
    {
        return $this->inTenant(fn () => ConnectedAccount::create(['provider' => 'google_calendar', 'external_id' => 'owner@acme.test', 'name' => 'owner@acme.test',
            'access_token_encrypted' => 'T', 'refresh_token_encrypted' => 'R', 'expires_at' => now()->addMonth(), 'settings' => $settings]));
    }

    private function sent(string $method, string $part): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === $method && str_contains(urldecode($c['url']), $part)));
    }

    private function hours(): array
    {
        return collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])->map(fn ($d) => ['day' => $d, 'enabled' => true, 'start' => '09:00', 'end' => '12:00'])->all();
    }

    public function test_a_staff_calendar_is_saved_and_its_access_is_verified(): void
    {
        $this->createTenant();
        $h = $this->authHeaders();
        $staff = $this->postJson('/api/v1/staff', ['name' => 'Ravi', 'google_calendar_id' => self::CAL], $h)->assertCreated()
            ->assertJsonPath('data.google_calendar_id', self::CAL)->assertJsonPath('data.google_calendar_access', null)->json('data.id');
        $this->patchJson("/api/v1/staff/$staff", ['google_calendar_id' => 'bad id/../x'], $h)->assertStatus(422);

        $verify = fn (array $body = []) => $this->postJson("/api/v1/staff/$staff/google-calendar/verify", $body, $h);
        $verify()->assertStatus(409); // Google is not connected yet
        $this->connectGoogle();

        $this->answer = fn ($r, $url) => Http::response(['summary' => 'Ravi', 'accessRole' => 'writer', 'timeZone' => 'Asia/Kolkata', 'items' => []]);
        $verify()->assertOk()->assertJsonPath('data.writable', true)->assertJsonPath('data.access_role', 'writer')->assertJsonPath('data.name', 'Ravi')->assertJsonPath('data.account', 'owner@acme.test');
        $this->assertStringEndsWith('/calendars/'.rawurlencode(self::CAL).'/events', strtok($this->calls[0]['url'], '?'));
        $this->getJson("/api/v1/staff/$staff", $h)->assertJsonPath('data.google_calendar_access', 'writer')->assertJsonPath('data.google_calendar_checked_at', fn ($v) => $v !== null);

        // Another id can be tried before saving it; the saved check is left alone.
        $this->answer = fn () => Http::response(['accessRole' => 'reader', 'items' => []]);
        $verify(['calendar_id' => 'team@group.calendar.google.com'])->assertOk()->assertJsonPath('data.writable', false);
        $this->getJson("/api/v1/staff/$staff", $h)->assertJsonPath('data.google_calendar_access', 'writer');

        $this->answer = fn () => Http::response(['error' => ['message' => 'Not Found']], 404);
        $verify()->assertOk()->assertJsonPath('data.access_role', 'none')->assertJsonPath('data.writable', false);

        // A new id clears the last check.
        $this->patchJson("/api/v1/staff/$staff", ['google_calendar_id' => 'other@acme.test'], $h)->assertOk()->assertJsonPath('data.google_calendar_access', null);
        $this->patchJson("/api/v1/staff/$staff", ['google_calendar_id' => ''], $h)->assertOk()->assertJsonPath('data.google_calendar_id', null);
        $verify()->assertStatus(422);
    }

    public function test_only_administrators_verify_and_only_their_own_staff(): void
    {
        $this->createTenant();
        $staff = $this->inTenant(fn () => StaffMember::create(['name' => 'Ravi', 'google_calendar_id' => self::CAL, 'working_hours' => $this->hours()]));

        Tenant::set(null);
        $this->app['auth']->forgetGuards();
        $this->createTenant(['operator']);
        $this->postJson("/api/v1/staff/{$staff->id}/google-calendar/verify", [], $this->authHeaders())->assertForbidden();

        Tenant::set(null);
        $this->app['auth']->forgetGuards();
        $this->createTenant();
        $this->connectGoogle();
        $this->postJson("/api/v1/staff/{$staff->id}/google-calendar/verify", [], $this->authHeaders())->assertNotFound();
        $this->assertSame([], $this->calls);
    }

    public function test_bookings_use_the_staff_calendar_for_busy_times_and_events(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 03:00:00', 'UTC')); // a Monday, 08:30 in India
        $this->createTenant();
        $h = $this->authHeaders();
        $ravi = $this->postJson('/api/v1/staff', ['name' => 'Ravi', 'working_hours' => $this->hours(), 'google_calendar_id' => self::CAL], $h)->assertCreated()->json('data.id');
        $meena = $this->postJson('/api/v1/staff', ['name' => 'Meena', 'working_hours' => $this->hours()], $h)->assertCreated()->json('data.id');
        $link = $this->postJson('/api/v1/scheduling-links', ['name' => 'Visit', 'duration_minutes' => 60, 'buffer_minutes' => 0, 'min_notice_minutes' => 0, 'staff_ids' => [$ravi]], $h)->assertCreated()->json('data');
        $this->connectGoogle(); // the workspace calendar belongs to nobody

        $events = [];
        $this->answer = function ($r, $url) use (&$events) {
            if (str_ends_with($url, '/freeBusy')) {
                return Http::response(['calendars' => [self::CAL => ['busy' => [['start' => '2026-12-14T04:30:00Z', 'end' => '2026-12-14T05:00:00Z']]]]]);
            }
            $key = urldecode($url);
            if ($r->method() === 'PUT' && ! isset($events[$key])) {
                return Http::response(['error' => ['message' => 'Not Found']], 404);
            }
            if ($r->method() === 'POST') {
                $events[$key.'/'.$r['id']] = true;
            }

            return $r->method() === 'DELETE' ? Http::response(null, 204) : Http::response(['id' => 'e']);
        };
        $slots = json_encode($this->getJson("/api/v1/booking/{$link['slug']}/slots?from=2026-12-14&to=2026-12-14&timezone=Asia/Kolkata")->assertOk()->json('data'));
        $this->assertStringNotContainsString('2026-12-14T04:30', $slots);
        $this->assertStringContainsString('2026-12-14T03:30', $slots);
        $this->assertSame([['id' => self::CAL]], $this->sent('POST', '/freeBusy')[0]['data']['items']);
        $book = fn (string $at) => $this->postJson("/api/v1/booking/{$link['slug']}", ['starts_at' => $at, 'name' => 'Asha', 'country_code' => '91', 'phone' => '9876543210']);
        $book('2026-12-14T04:30:00Z')->assertStatus(422);
        $book('2026-12-14T03:30:00Z')->assertCreated();

        $a = Appointment::withoutGlobalScopes()->sole();
        $id = str_replace('-', '', $a->id);
        $created = $this->sent('POST', '/calendars/'.self::CAL.'/events');
        $this->assertCount(1, $created);
        $this->assertSame([$id, 'opaque'], [$created[0]['data']['id'], $created[0]['data']['transparency']]);
        $this->assertSame([], $this->sent('POST', '/calendars/primary/events'));
        $this->assertSame(self::CAL, $a->google_calendar_id);

        // Given to a colleague without their own calendar: the event moves to the workspace calendar.
        $this->patchJson('/api/v1/appointments/'.$a->id, ['staff_member_id' => $meena], $h)->assertOk();
        $this->assertCount(1, $this->sent('DELETE', '/calendars/'.self::CAL.'/events/'.$id));
        $this->assertCount(1, $this->sent('POST', '/calendars/primary/events'));
        $this->assertSame('primary', $a->fresh()->google_calendar_id);

        $this->patchJson('/api/v1/appointments/'.$a->id, ['status' => 'cancelled'], $h)->assertOk();
        $this->assertCount(1, $this->sent('DELETE', '/calendars/primary/events/'.$id));
    }

    public function test_staff_without_a_calendar_of_their_own_keep_the_old_behaviour(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 03:00:00', 'UTC'));
        $this->createTenant();
        $h = $this->authHeaders();
        $staff = $this->postJson('/api/v1/staff', ['name' => 'Meena', 'working_hours' => $this->hours()], $h)->assertCreated()->json('data.id');
        $link = $this->postJson('/api/v1/scheduling-links', ['name' => 'Visit', 'duration_minutes' => 60, 'buffer_minutes' => 0, 'min_notice_minutes' => 0, 'staff_ids' => [$staff]], $h)->assertCreated()->json('data');
        $this->connectGoogle();
        $this->getJson("/api/v1/booking/{$link['slug']}/slots?from=2026-12-14&to=2026-12-14&timezone=Asia/Kolkata")->assertOk();
        $this->assertSame([], $this->sent('POST', '/freeBusy'), 'not the owner of the workspace calendar: nothing to ask');

        $this->inTenant(fn () => ConnectedAccount::where('provider', 'google_calendar')->sole()->update(['settings' => ['staff_member_id' => $staff]]));
        $this->answer = fn ($r, $url) => str_ends_with($url, '/freeBusy') ? Http::response(['calendars' => ['primary' => ['busy' => []]]]) : Http::response([]);
        $this->getJson("/api/v1/booking/{$link['slug']}/slots?from=2026-12-14&to=2026-12-14&timezone=Asia/Kolkata")->assertOk();
        $this->assertSame([['id' => 'primary']], $this->sent('POST', '/freeBusy')[0]['data']['items']);
    }
}
