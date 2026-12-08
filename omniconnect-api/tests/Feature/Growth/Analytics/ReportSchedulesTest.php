<?php

namespace Tests\Feature\Growth\Analytics;

use App\Mail\Reports\AccountReportMail;
use App\Mail\Reports\InboxReportMail;
use App\Mail\Reports\WhatsAppCallsReportMail;
use App\Models\AccountReportSchedule;
use App\Models\InboxReportSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Growth\GrowthTestCase;

class ReportSchedulesTest extends GrowthTestCase
{
    use AnalyticsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAnalytics();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_inbox_schedule_crud_arms_next_run(): void
    {
        $base = '/api/v1/analytics/inbox/report-schedules';
        $created = $this->postJson($base, ['recipients' => ['a@example.com'], 'report_day' => 'Monday'], $this->authHeaders())
            ->assertStatus(201)->json('data');
        $this->assertSame('monday', $created['report_day']);
        $this->assertSame('Asia/Kolkata', $created['timezone']);
        // Wed 2026-06-10 12:00 IST → next Monday 2026-06-15 09:00 IST = 03:30 UTC
        $this->assertSame('2026-06-15 03:30:00', InboxReportSchedule::withoutGlobalScopes()->find($created['id'])->next_run_at->utc()->format('Y-m-d H:i:s'));
        $this->assertArrayNotHasKey('run_token', $created);

        $this->postJson($base, ['recipients' => ['not-an-email'], 'report_day' => 'monday'], $this->authHeaders())->assertStatus(422);

        $this->getJson($base, $this->authHeaders())->assertOk()->assertJsonCount(1, 'data');
        $this->putJson("$base/{$created['id']}", ['is_active' => false], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.next_run_at', null);
        $this->deleteJson("$base/{$created['id']}", [], $this->authHeaders())->assertOk();
        $this->getJson($base, $this->authHeaders())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_due_weekly_reports_are_mailed_once(): void
    {
        Mail::fake();
        $this->seedInbox();
        $this->postJson('/api/v1/analytics/inbox/report-schedules', ['recipients' => ['boss@example.com'], 'report_day' => 'wednesday'], $this->authHeaders())->assertStatus(201);
        $this->postJson('/api/v1/analytics/whatsapp-calls/report-schedules', ['recipients' => ['calls@example.com'], 'report_day' => 'wednesday'], $this->authHeaders())->assertStatus(201);

        // Next Wednesday 09:00 IST; jump to just after it.
        Carbon::setTestNow(Carbon::parse('2026-06-17 03:31:00', 'UTC'));
        $this->artisan('analytics:dispatch-due-reports')->assertSuccessful();

        Mail::assertSent(InboxReportMail::class, function (InboxReportMail $m) {
            return $m->hasTo('boss@example.com') && $m->values['businessCode'] === $this->business->business_code
                && str_contains($m->csv, 'Contact Name') && $m->csvName === 'inbox-tickets.csv';
        });
        Mail::assertSent(WhatsAppCallsReportMail::class, fn ($m) => $m->hasTo('calls@example.com'));

        $schedule = InboxReportSchedule::withoutGlobalScopes()->first();
        $this->assertNotNull($schedule->last_sent_at);
        $this->assertNull($schedule->run_token);
        $this->assertSame('2026-06-24 03:30:00', $schedule->next_run_at->utc()->format('Y-m-d H:i:s'));

        // Running again in the same week sends nothing new.
        $this->artisan('analytics:dispatch-due-reports')->assertSuccessful();
        Mail::assertSent(InboxReportMail::class, 1);

        $html = (new InboxReportMail(['businessCode' => 'ABC', 'dateRange' => 'x', 'openTickets' => 1, 'pendingTickets' => 2,
            'solvedTickets' => 3, 'expiredTickets' => 0, 'missedChats' => 0, 'avgFirstResponseTime' => '1m 0s', 'avgResolutionTime' => '-']))->render();
        $this->assertStringContainsString('Weekly Team Inbox Analytics Report', $html);
    }

    public function test_account_schedule_crud_and_send(): void
    {
        Mail::fake();
        $base = '/api/v1/account-report-schedules';
        $daily = $this->postJson($base, ['repeat_every' => 'day', 'recipients' => ['owner@example.com']], $this->authHeaders())
            ->assertStatus(201)->json('data');
        $this->assertNull($daily['report_day']);
        $this->postJson($base, ['repeat_every' => 'day', 'recipients' => ['x@example.com']], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'A daily report schedule already exists.');
        $weekly = $this->postJson($base, ['repeat_every' => 'week', 'report_day' => 'friday', 'recipients' => ['w@example.com']], $this->authHeaders())
            ->assertStatus(201)->json('data');
        $this->patchJson("$base/{$weekly['id']}", ['report_day' => 'saturday'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.report_day', 'saturday');
        $this->getJson($base, $this->authHeaders())->assertOk()->assertJsonCount(2, 'data');
        $this->deleteJson("$base/{$weekly['id']}", [], $this->authHeaders())->assertOk();

        // daily fires tomorrow 09:00 IST (today's 09:00 already passed at 12:00 IST)
        $row = AccountReportSchedule::withoutGlobalScopes()->find($daily['id']);
        $this->assertSame('2026-06-11 03:30:00', $row->next_sent_at->utc()->format('Y-m-d H:i:s'));

        $this->makeContact('919811111111');
        Carbon::setTestNow(Carbon::parse('2026-06-11 03:30:30', 'UTC'));
        $this->artisan('analytics:dispatch-due-reports')->assertSuccessful();
        Mail::assertSent(AccountReportMail::class, fn ($m) => $m->hasTo('owner@example.com') && $m->values['cadence'] === 'Daily'
            && $m->values['dateRange'] === '10 Jun 2026 – 10 Jun 2026' && $m->values['newContacts'] === 1);
        $row->refresh();
        $this->assertSame('2026-06-12 03:30:00', $row->next_sent_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNotNull($row->last_sent_at);
    }
}
