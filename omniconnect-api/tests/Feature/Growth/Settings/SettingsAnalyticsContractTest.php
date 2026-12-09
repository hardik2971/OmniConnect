<?php

namespace Tests\Feature\Growth\Settings;

use App\Models\AccountReportSchedule;
use App\Models\AutomationRule;
use App\Models\BusinessUser;
use App\Models\Conversation;
use App\Models\InboxReportSchedule;
use App\Models\Notification;
use App\Models\Team;
use App\Models\TeamInboxSetting;
use App\Models\TeamUser;
use App\Models\User;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Notifications\NotificationService;
use App\Services\Settings\InboxSettingsService;
use App\Support\Timezones;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Growth\Analytics\AnalyticsTestHelpers;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * Contract tests for the Settings / Analytics screens, posting exactly what the front sends:
 * analytics (inbox + calls), business hours timezones, report schedules (send time + timezone),
 * teams (member picker, default General team), inbox & chatbot settings (persist + engine) and
 * notification preferences (shape + filtering).
 */
class SettingsAnalyticsContractTest extends GrowthTestCase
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

    private function api(string $url, array $q = [])
    {
        return $this->getJson('/api/v1/'.$url.($q ? '?'.http_build_query($q) : ''), $this->authHeaders());
    }

    // ── Analytics › Inbox (crash: d.map is not a function) ──────────────────

    public function test_inbox_analytics_screen_params_and_shapes(): void
    {
        $s = $this->seedInbox();
        // rangeParams() + operator filter + table paging exactly as the screen sends them.
        $params = ['from_date' => '2026-06-08', 'to_date' => '2026-06-10', 'operator_ids' => $s['op1']->id];

        $filters = $this->api('analytics/inbox/filters')->assertOk()->json('data');
        $this->assertIsArray($filters['operators']);
        $this->assertArrayHasKey('name', $filters['operators'][0]);
        $this->assertIsArray($filters['teams']);

        $overview = $this->api('analytics/inbox/overview', $params)->assertOk()->json('data');
        $this->assertSame(1, $overview['solved_tickets']);
        $this->assertSame(1, $overview['pending_tickets']);

        $charts = $this->api('analytics/inbox/charts', $params)->assertOk()->json('data');
        foreach (['ticket_status_trend', 'ticket_duration_trend', 'tag_counts', 'frt_trend', 'resolution_trend'] as $k) {
            $this->assertIsList($charts[$k], $k);
        }
        $this->assertIsArray($charts['status_totals']);

        // Messages is an aggregate object (not a list): trends are lists, the rest counters.
        $messages = $this->api('analytics/inbox/messages', $params)->assertOk()->json('data');
        $this->assertIsList($messages['sent_received_trend']);
        $this->assertIsList($messages['sent_by_type_trend']);
        $this->assertSame(['sent', 'delivered', 'read', 'failed', 'unread'], array_keys($messages['delivery_status']));

        // Operator table: {data: [...], pagination: {page, limit, total}} inside the envelope.
        $table = $this->api('analytics/inbox/operator-performance', $params + ['page' => 1, 'limit' => 10, 'sort_by' => 'tickets_solved', 'sort_order' => 'desc'])
            ->assertOk()->json('data');
        $this->assertIsList($table['data']);
        $this->assertSame(['page' => 1, 'limit' => 10, 'total' => 1], $table['pagination']);
        $this->assertSame('Alice', $table['data'][0]['operator_name']);
        $this->assertSame(1, $table['data'][0]['tickets_solved']);

        $search = $this->api('analytics/inbox/operator-performance', ['from_date' => '2026-06-08', 'to_date' => '2026-06-10', 'search' => 'Bob', 'page' => 1, 'limit' => 10])->json('data');
        $this->assertSame(['Bob'], array_column($search['data'], 'operator_name'));

        foreach (['ticket_level' => 'Contact Name', 'overview' => 'Metric', 'operator_performance' => 'Operator Name'] as $type => $header) {
            $csv = $this->api('analytics/inbox/export', $params + ['export_type' => $type])->assertOk();
            $this->assertStringContainsString($header, $csv->getContent());
        }
    }

    public function test_calls_analytics_screen_params_and_shapes(): void
    {
        $agent = $this->makeOperator('Carl');
        $params = ['from_date' => '2026-06-04', 'to_date' => '2026-06-10', 'agent_ids' => $agent->id];

        $this->assertIsList($this->api('analytics/whatsapp-calls/filters')->assertOk()->json('data.agents'));
        $overview = $this->api('analytics/whatsapp-calls/overview', $params)->assertOk()->json('data');
        $this->assertArrayHasKey('total_call_volume', $overview);
        $this->assertArrayHasKey('outbound_connection_rate', $overview);
        $charts = $this->api('analytics/whatsapp-calls/charts', $params)->assertOk()->json('data');
        $this->assertIsList($charts['call_volume_trend']);
        $this->assertIsList($charts['duration_trend']);
        $this->assertIsList($charts['connection_rate_trend']);
        $table = $this->api('analytics/whatsapp-calls/agent-performance', $params + ['page' => 1, 'limit' => 10, 'sort_by' => 'total_calls_handled', 'sort_order' => 'desc'])
            ->assertOk()->json('data');
        $this->assertIsList($table['data']);
        $this->assertArrayHasKey('total', $table['pagination']);
        $this->api('analytics/whatsapp-calls/export', $params + ['export_type' => 'call_level'])->assertOk();
    }

    // ── Report schedules: send time + timezone ──────────────────────────────

    public function test_weekly_report_schedule_with_send_time_and_legacy_timezone(): void
    {
        $base = '/api/v1/analytics/inbox/report-schedules';
        // Exact ReportSchedulesCard body; the browser may hand us the legacy Asia/Calcutta link.
        $created = $this->postJson($base, [
            'report_day' => 'friday', 'send_time' => '17:30', 'timezone' => 'Asia/Calcutta',
            'recipients' => ['boss@example.com'], 'is_active' => true,
        ], $this->authHeaders())->assertStatus(201)->json('data');
        $this->assertSame('17:30', $created['send_time']);
        $this->assertSame('Asia/Kolkata', $created['timezone']);
        // Wed 2026-06-10 12:00 IST → Fri 2026-06-12 17:30 IST = 12:00 UTC.
        $this->assertSame('2026-06-12 12:00:00', InboxReportSchedule::withoutGlobalScopes()->find($created['id'])->next_run_at->utc()->format('Y-m-d H:i:s'));

        $updated = $this->putJson("$base/{$created['id']}", [
            'report_day' => 'friday', 'send_time' => '08:15', 'timezone' => 'Europe/London', 'recipients' => ['boss@example.com'], 'is_active' => true,
        ], $this->authHeaders())->assertOk()->json('data');
        $this->assertSame('08:15', $updated['send_time']);
        $this->assertSame('2026-06-12 07:15:00', InboxReportSchedule::withoutGlobalScopes()->find($created['id'])->next_run_at->utc()->format('Y-m-d H:i:s'));

        $this->postJson($base, ['report_day' => 'friday', 'send_time' => '25:00', 'timezone' => 'Asia/Kolkata', 'recipients' => ['a@example.com'], 'is_active' => true], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('send_time');
        $this->postJson($base, ['report_day' => 'friday', 'send_time' => '09:00', 'timezone' => 'Mars/Base', 'recipients' => ['a@example.com'], 'is_active' => true], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('timezone');

        $list = $this->api('analytics/inbox/report-schedules')->assertOk()->json('data');
        $this->assertSame('08:15', $list[0]['send_time']);
    }

    public function test_due_weekly_report_fires_at_its_send_time(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->postJson('/api/v1/analytics/whatsapp-calls/report-schedules', [
            'report_day' => 'wednesday', 'send_time' => '18:00', 'timezone' => 'Asia/Kolkata', 'recipients' => ['c@example.com'], 'is_active' => true,
        ], $this->authHeaders())->assertStatus(201);

        // 17:59 IST: not yet. 18:01 IST (12:31 UTC): sent.
        Carbon::setTestNow(Carbon::parse('2026-06-10 12:29:00', 'UTC'));
        $this->artisan('analytics:dispatch-due-reports')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        Carbon::setTestNow(Carbon::parse('2026-06-10 12:31:00', 'UTC'));
        $this->artisan('analytics:dispatch-due-reports')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\Reports\WhatsAppCallsReportMail::class, 1);
    }

    public function test_account_report_schedule_front_payload(): void
    {
        $base = '/api/v1/account-report-schedules';
        $created = $this->postJson($base, [
            'repeat_every' => 'week', 'report_day' => 'monday', 'send_time' => '07:45', 'timezone' => 'America/New_York',
            'recipients' => ['ceo@example.com'], 'is_active' => true,
        ], $this->authHeaders())->assertStatus(201)->json('data');
        $this->assertSame('07:45', $created['send_time']);
        $this->assertSame('America/New_York', $created['timezone']);
        // Mon 2026-06-15 07:45 EDT = 11:45 UTC.
        $this->assertSame('2026-06-15 11:45:00', AccountReportSchedule::withoutGlobalScopes()->find($created['id'])->next_sent_at->utc()->format('Y-m-d H:i:s'));

        // Daily, business timezone (timezone null) — edited from the list.
        $this->patchJson("$base/{$created['id']}", [
            'repeat_every' => 'day', 'report_day' => null, 'send_time' => '10:00', 'timezone' => null, 'recipients' => ['ceo@example.com'], 'is_active' => true,
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.repeat_every', 'day')->assertJsonPath('data.timezone', null);
        // Today 10:00 IST is still ahead of 12:00 IST? No → tomorrow 10:00 IST = 04:30 UTC.
        $this->assertSame('2026-06-11 04:30:00', AccountReportSchedule::withoutGlobalScopes()->find($created['id'])->next_sent_at->utc()->format('Y-m-d H:i:s'));

        $list = $this->api('account-report-schedules')->assertOk()->json('data');
        $this->assertIsList($list);
        $this->assertSame('10:00', $list[0]['send_time']);
    }

    // ── Business hours ──────────────────────────────────────────────────────

    public function test_business_hours_accept_legacy_and_canonical_timezones(): void
    {
        $this->assertSame('Asia/Kolkata', $this->api('business-hours')->assertOk()->json('data.timezone'));
        $days = array_map(fn ($d) => ['day' => $d, 'enabled' => true, 'start' => '09:00', 'end' => '18:00'],
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);

        foreach (['Asia/Kolkata' => 'Asia/Kolkata', 'Asia/Calcutta' => 'Asia/Kolkata', 'US/Eastern' => 'America/New_York', 'Europe/Kiev' => 'Europe/Kyiv'] as $sent => $stored) {
            $this->putJson('/api/v1/business-hours', ['timezone' => $sent, 'enabled' => true, 'days' => $days, 'away_message' => 'Back soon'], $this->authHeaders())
                ->assertOk()->assertJsonPath('data.timezone', $stored);
            $this->assertSame($stored, $this->api('business-hours')->json('data.timezone'));
        }
        $this->putJson('/api/v1/business-hours', ['timezone' => 'Not/AZone', 'enabled' => true, 'days' => $days], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('timezone');

        $this->assertSame('Asia/Kolkata', Timezones::normalize('asia/calcutta'));
        $this->assertSame('UTC', Timezones::normalize('Etc/UTC'));
        $this->assertNull(Timezones::normalize(''));
    }

    // ── Teams ───────────────────────────────────────────────────────────────

    public function test_teams_member_picker_and_default_team_has_owner(): void
    {
        $op = $this->makeOperator('Olga');

        // First list → default "General" team, owner already a member.
        $list = $this->api('teams')->assertOk()->json('data');
        $this->assertSame('General', $list[0]['name']);
        $this->assertTrue($list[0]['is_default']);
        $this->assertSame([$this->user->id], array_column($list[0]['members'], 'id'));
        $this->assertSame(1, $list[0]['members_count']);

        // Create with the picker (toBody shape).
        $team = $this->postJson('/api/v1/teams', ['name' => 'Sales', 'description' => null, 'user_ids' => [$op->id, $this->user->id]], $this->authHeaders())
            ->assertStatus(201)->json('data');
        $this->assertSame(2, $team['members_count']);

        // Edit: picker sends the full member list (sync).
        $this->patchJson("/api/v1/teams/{$team['id']}", ['name' => 'Sales EU', 'description' => 'EU leads', 'user_ids' => [$op->id]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.name', 'Sales EU')->assertJsonPath('data.members_count', 1)->assertJsonPath('data.members.0.id', $op->id);

        $this->patchJson("/api/v1/teams/{$team['id']}", ['name' => 'Sales EU', 'description' => null, 'user_ids' => []], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.members_count', 0);
    }

    public function test_registration_creates_general_team_with_owner(): void
    {
        [$user, $business] = app(\App\Services\AuthService::class)->register([
            'name' => 'New Owner', 'email' => 'owner-'.uniqid().'@example.com', 'password' => 'Password123', 'business_name' => 'Acme',
        ]);
        $team = Team::withoutGlobalScopes()->where('business_id', $business->id)->first();
        $this->assertSame('General', $team->name);
        $this->assertTrue($team->is_default);
        $this->assertTrue(TeamUser::where('team_id', $team->id)->where('user_id', $user->id)->exists());
    }

    public function test_data_fix_migration_adds_owner_to_empty_default_team(): void
    {
        $empty = $this->inTenant(fn () => Team::create(['name' => 'General', 'is_default' => true]));
        $other = $this->createTenant(['owner']);
        $filled = Tenant_run($other[1]->id, fn () => Team::create(['name' => 'General', 'is_default' => true]));
        $someone = $this->makeOperator('Already here');
        TeamUser::create(['team_id' => $filled->id, 'user_id' => $someone->id]);

        $migration = require database_path('migrations/2026_12_08_000510_add_owner_to_empty_default_teams.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame([$empty->business->owner_user_id], TeamUser::where('team_id', $empty->id)->pluck('user_id')->all());
        $this->assertSame([$someone->id], TeamUser::where('team_id', $filled->id)->pluck('user_id')->all());
    }

    // ── Inbox & chatbot settings ────────────────────────────────────────────

    public function test_inbox_settings_persist_with_front_payloads(): void
    {
        $defaults = $this->api('inbox-settings')->assertOk()->json('data');
        $this->assertSame('off', $defaults['auto_assign_mode']);
        $this->assertFalse($defaults['welcome_enabled']);
        $this->assertNotSame('', $defaults['welcome_message']);

        $body = ['auto_assign_mode' => 'least_busy', 'max_open_per_agent' => 5, 'auto_resolve_hours' => 48,
            'welcome_enabled' => true, 'welcome_message' => 'Hi {{name}}, thanks for writing!'];
        $saved = $this->putJson('/api/v1/inbox-settings', $body, $this->authHeaders())->assertOk()->json('data');
        foreach ($body as $k => $v) {
            $this->assertSame($v, $saved[$k], $k);
        }
        $this->assertSame($saved['welcome_message'], $this->api('inbox-settings')->json('data.welcome_message'));
        // The welcome message is the built-in rule the rule engine runs.
        $rule = $this->inTenant(fn () => AutomationRule::where('built_in', true)->where('name', 'Welcome Message')->first());
        $this->assertTrue($rule->is_active);
        $this->assertSame('Hi {{name}}, thanks for writing!', $rule->action_config['text']);

        $this->putJson('/api/v1/inbox-settings', ['auto_assign_mode' => 'sideways'], $this->authHeaders())->assertStatus(422);
        $this->putJson('/api/v1/inbox-settings', ['welcome_enabled' => true, 'welcome_message' => null], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('welcome_message');

        // Personal preferences card.
        $this->patchJson('/api/v1/team-inbox-settings', ['show_agent_name' => true, 'show_typing_indicator' => true], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.show_agent_name', true)->assertJsonPath('data.show_typing_indicator', true);

        // Chatbot card (toBody shape).
        $this->putJson('/api/v1/bot/chatbot-settings', [
            'default_flow_id' => null, 'fallback_enabled' => true, 'fallback_message' => 'Sorry?', 'fallback_max_triggers' => 2,
            'timer_minutes' => 30, 'exit_notification_enabled' => true, 'exit_notification_message' => 'Closing soon', 'exit_notification_minutes_before' => 5,
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.fallback_max_triggers', 2)->assertJsonPath('data.timer_minutes', 30);
    }

    public function test_engine_auto_assigns_with_cap_and_auto_resolves(): void
    {
        // Real inbox services (the base test case swaps in recording fakes).
        $this->app->forgetInstance(ConversationService::class);
        $a = $this->makeOperator('Ann');
        $b = $this->makeOperator('Ben');
        $team = $this->inTenant(fn () => Team::create(['name' => 'Support', 'is_default' => true]));
        foreach ([$a, $b] as $u) {
            TeamUser::create(['team_id' => $team->id, 'user_id' => $u->id]);
        }
        $this->putJson('/api/v1/inbox-settings', ['auto_assign_mode' => 'least_busy', 'max_open_per_agent' => 1, 'auto_resolve_hours' => 2], $this->authHeaders())->assertOk();

        $svc = app(InboxSettingsService::class);
        $c1 = $this->makeConversation('919811111111', ['team_id' => $team->id, 'is_bot_active' => true]);
        $c2 = $this->makeConversation('919822222222', ['team_id' => $team->id, 'is_bot_active' => true]);
        $c3 = $this->makeConversation('919833333333', ['team_id' => $team->id, 'is_bot_active' => true]);

        $first = $this->inTenant(fn () => $svc->autoAssign($c1));
        $second = $this->inTenant(fn () => $svc->autoAssign($c2));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], [$first, $second]);
        // Both members are at the cap of 1 open chat → nobody is picked.
        $this->assertNull($this->inTenant(fn () => $svc->autoAssign($c3)));
        $this->assertNull($c3->fresh()->assignee_id);

        // The inbound listener applies it too (no active chatbot flow → human-handled).
        $this->putJson('/api/v1/inbox-settings', ['max_open_per_agent' => 0], $this->authHeaders())->assertOk();
        $msg = $this->makeMessage($c3, 'inbound', '2026-06-10 06:29:00');
        $this->inTenant(fn () => \App\Events\Domain\InboundMessageReceived::dispatch($msg));
        $this->assertNotNull($c3->fresh()->assignee_id);

        // Off → untouched.
        $this->putJson('/api/v1/inbox-settings', ['auto_assign_mode' => 'off'], $this->authHeaders())->assertOk();
        $c4 = $this->makeConversation('919844444444', ['team_id' => $team->id]);
        $this->assertNull($this->inTenant(fn () => $svc->autoAssign($c4)));

        // Auto-solve: silent for 3h > 2h window.
        $this->inTenant(fn () => Conversation::whereKey($c1->id)->update(['last_message_at' => now()->subHours(3)]));
        $this->inTenant(fn () => Conversation::whereKey($c2->id)->update(['last_message_at' => now()->subMinutes(30)]));
        $this->artisan('inbox:auto-resolve')->assertSuccessful();
        $this->assertSame('solved', $c1->fresh()->status);
        $this->assertNotNull($c1->fresh()->resolved_at);
        $this->assertSame('open', $c2->fresh()->status);
    }

    public function test_replies_are_signed_when_show_agent_name_is_on(): void
    {
        $this->assertSame('Hello', OutboundMessageService::signedBody('Hello', $this->user, 'user', $this->business->id));
        $this->inTenant(fn () => TeamInboxSetting::create(['user_id' => $this->user->id, 'show_agent_name' => true]));
        $this->assertSame("*Test User*:\nHello", OutboundMessageService::signedBody('Hello', $this->user, 'user', $this->business->id));
        $this->assertSame('Hello', OutboundMessageService::signedBody('Hello', $this->user, 'bot', $this->business->id));
    }

    // ── Notification preferences ────────────────────────────────────────────

    public function test_notification_preferences_shape_and_filtering(): void
    {
        $prefs = $this->api('notification-preferences')->assertOk()->json('data');
        $this->assertTrue($prefs['in_app_enabled']);
        $this->assertSame(['desktop' => true, 'sound' => true], $prefs['events']['msg_received']);
        $this->assertSame([], $prefs['muted_types']);

        // Exact PrefsEditor body.
        $body = [
            'in_app_enabled' => true, 'allow_desktop' => true, 'allow_sound' => false, 'muted_types' => ['campaign', 'system'],
            'events' => [
                'chat_initiated' => ['desktop' => true, 'sound' => true], 'msg_received' => ['desktop' => false, 'sound' => false],
                'assigned_agent' => ['desktop' => true, 'sound' => true], 'assigned_team' => ['desktop' => true, 'sound' => false],
                'assigned_message' => ['desktop' => true, 'sound' => true],
            ],
        ];
        $saved = $this->patchJson('/api/v1/notification-preferences', $body, $this->authHeaders())->assertOk()->json('data');
        $this->assertSame(['campaign', 'system'], $saved['muted_types']);
        $this->assertFalse($saved['allow_sound']);
        $this->assertSame(['desktop' => false, 'sound' => false], $saved['events']['msg_received']);
        $this->assertSame(['desktop' => true, 'sound' => false], $saved['events']['assigned_team']);

        // Muted types never reach the bell — personal and business-wide rows alike.
        $n = new NotificationService(app(\App\Services\Notifications\PushService::class)); // real one (the base case fakes it)
        $n->notify($this->business->id, [$this->user->id], 'campaign', 'Campaign done');
        $n->notify($this->business->id, [$this->user->id], 'conversation', 'New chat');
        $n->notify($this->business->id, '*', 'system', 'Maintenance tonight');
        $n->notify($this->business->id, '*', 'template', 'Template approved');
        $titles = $this->api('notifications')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['New chat', 'Template approved'], array_column($titles, 'title'));

        // Bell off hides business-wide rows too.
        $this->patchJson('/api/v1/notification-preferences', ['in_app_enabled' => false], $this->authHeaders())->assertOk();
        $n->notify($this->business->id, [$this->user->id], 'conversation', 'Hidden');
        $this->assertSame(['New chat'], array_column($this->api('notifications')->json('data'), 'title'));
    }
}

/** Tenant::run shorthand for a business other than the current one. */
function Tenant_run(string $businessId, callable $fn): mixed
{
    return \App\Support\Tenant::run($businessId, $fn);
}
