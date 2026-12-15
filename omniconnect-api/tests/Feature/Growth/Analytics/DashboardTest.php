<?php

namespace Tests\Feature\Growth\Analytics;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Growth\GrowthTestCase;

class DashboardTest extends GrowthTestCase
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

    public function test_dashboard_overview(): void
    {
        $this->seedInbox(); // 4 contacts created "now", 2 outbound + 3 inbound messages
        $conv = $this->makeConversation('919800000077');
        $this->makeMessage($conv, 'outbound', '2026-06-10 05:00:00');
        $this->makeMessage($conv, 'inbound', '2026-06-10 05:10:00');

        if (Schema::hasTable('campaigns')) {
            $id = (string) Str::uuid();
            DB::table('campaigns')->insert(['id' => $id, 'business_id' => $this->business->id, 'name' => 'Summer', 'status' => 'sending',
                'published_at' => now(), 'sent_count' => 10, 'read_count' => 5, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('campaigns')->insert(['id' => (string) Str::uuid(), 'business_id' => $this->business->id, 'name' => 'Later',
                'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);
        }

        $data = $this->getJson('/api/v1/dashboard/overview', $this->authHeaders())->assertOk()->json('data');

        $this->assertSame(5, $data['total_contacts']);
        $this->assertSame(5, $data['contacts_added_this_month']);
        $this->assertSame(3, $data['messages_sent']);
        $this->assertSame(3, $data['messages_sent_this_week']); // week starts Mon 2026-06-08 IST
        $this->assertEquals(33.3, $data['response_rate']); // 1 of 3 outbound messages got a later reply
        $this->assertSame(90, $data['average_response_time_seconds']); // c1 waited 60 s, c2 120 s for the team
        $this->assertSame(4, $data['conversations_in_range']);
        $this->assertSame(0, $data['automated_conversations']);
        $this->assertSame(2, $data['resolved_in_range']);
        $this->assertSame(['sent' => 2, 'delivered' => 2, 'failed' => 1], $data['messages_in_range']);
        $this->assertSame(['date' => '2026-06-10', 'total' => 1, 'automated' => 0], end($data['conversations_by_day']));
        $this->assertCount(7, $data['conversations_by_day']);
        $this->assertSame(1, $data['bot_conversations']); // c4 resolved without operator within 24h
        $this->assertCount(4, $data['recent_messages']); // c4 has no messages
        $this->assertSame('919800000077', ltrim($data['recent_messages'][0]['contact_phone'], '+'));
        if (Schema::hasTable('campaigns')) {
            $this->assertSame(1, $data['live_campaigns']);
            $this->assertSame(2, $data['active_campaigns']);
            $this->assertSame('Summer', $data['campaigns'][0]['name']);
            $this->assertSame(50, $data['campaigns'][0]['open_rate']);
        }
    }

    /** The dashboard page: GET /dashboard/overview?range=7d|30d|90d (exact query the front sends). */
    public function test_dashboard_overview_counts_open_chats_and_messages_by_day_for_the_range(): void
    {
        $this->seedInbox(); // c2 pending (op1), c3 open (op2), c1/c4 resolved
        $this->makeConversation('919800000055', ['status' => 'open']); // open and unassigned

        $week = $this->getJson('/api/v1/dashboard/overview?range=7d', $this->authHeaders())->assertOk()->json('data');
        $this->assertSame('7d', $week['range']);
        $this->assertSame(3, $week['open_conversations']);
        $this->assertSame(1, $week['unassigned_conversations']);
        $this->assertCount(7, $week['messages_by_day']);
        $this->assertSame('2026-06-10', end($week['messages_by_day'])['date']);
        $byDate = collect($week['messages_by_day'])->keyBy('date');
        $this->assertSame(['date' => '2026-06-09', 'sent' => 1, 'received' => 2], $byDate['2026-06-09']);
        $this->assertSame(['date' => '2026-06-08', 'sent' => 1, 'received' => 1], $byDate['2026-06-08']);
        $this->assertSame('inbound', $week['recent_messages'][0]['direction']);
        $this->assertArrayHasKey('text', $week['recent_messages'][0]);

        $month = $this->getJson('/api/v1/dashboard/overview?range=30d', $this->authHeaders())->assertOk()->json('data');
        $this->assertCount(30, $month['messages_by_day']);
        $this->assertSame('30d', $month['range']);
        $this->assertCount(90, $this->getJson('/api/v1/dashboard/overview?range=90d', $this->authHeaders())->json('data.messages_by_day'));
        $this->getJson('/api/v1/dashboard/overview?range=1y', $this->authHeaders())->assertStatus(422);
    }
}
