<?php

namespace Tests\Feature\Growth\Analytics;

use App\Models\Tag;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Growth\GrowthTestCase;

class InboxAnalyticsTest extends GrowthTestCase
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

    private function api(string $path, array $q = [])
    {
        return $this->getJson('/api/v1/analytics/inbox/'.$path.'?'.http_build_query($q), $this->authHeaders());
    }

    public function test_overview_counts_tickets_and_times(): void
    {
        $this->seedInbox();

        $res = $this->api('overview', $this->range())->assertOk()->assertJsonPath('success', true);
        $this->assertSame([
            'open_tickets' => 1, 'pending_tickets' => 1, 'solved_tickets' => 2, 'solved_by_bot' => 1,
            'solved_by_operator' => 1, 'opened_tickets' => 4, 'expired_tickets' => 0, 'missed_chats' => 0,
            'average_first_response_time_seconds' => 90, 'average_resolution_time_seconds' => 2700,
        ], $res->json('data'));
    }

    public function test_charts_bucket_by_business_day_and_tags(): void
    {
        $s = $this->seedInbox();
        $tag = $this->inTenant(fn () => Tag::create(['name' => 'VIP']));
        DB::table('conversation_tag')->insert(['conversation_id' => $s['c1']->id, 'tag_id' => $tag->id]);

        $data = $this->api('charts', $this->range())->assertOk()->json('data');
        $this->assertSame(['2026-06-08', '2026-06-09', '2026-06-10'], array_column($data['ticket_status_trend'], 'date'));
        $this->assertSame([1, 2, 1], array_column($data['ticket_status_trend'], 'opened'));
        $this->assertSame([1, 0, 1], array_column($data['ticket_status_trend'], 'solved'));
        $this->assertSame([60, 120, 0], array_column($data['frt_trend'], 'average_first_response_time_seconds'));
        $this->assertSame(2, $data['status_totals']['solved']);
        $this->assertSame([['tag' => 'VIP', 'count' => 1]], $data['tag_counts']);
    }

    public function test_messages_analytics(): void
    {
        $this->seedInbox();
        $data = $this->api('messages', $this->range())->assertOk()->json('data');

        $this->assertSame([1, 1, 0], array_column($data['sent_received_trend'], 'sent'));
        $this->assertSame([1, 2, 0], array_column($data['sent_received_trend'], 'received'));
        $this->assertSame(['sent' => 0, 'delivered' => 0, 'read' => 1, 'failed' => 1, 'unread' => 3], $data['delivery_status']);
        $this->assertSame(2, $data['total_by_type']['service']);
    }

    public function test_operator_performance_and_filters(): void
    {
        $s = $this->seedInbox();
        $data = $this->api('operator-performance', $this->range())->assertOk()->json('data');

        $this->assertSame(2, $data['pagination']['total']);
        $alice = $data['data'][0];
        $this->assertSame('Alice', $alice['operator_name']);
        $this->assertSame(1, $alice['tickets_solved']);
        $this->assertSame(2, $alice['tickets_assigned']);
        $this->assertSame(1, $alice['current_pending_tickets']);
        $this->assertSame(90, $alice['average_first_response_time_seconds']);
        $this->assertSame(3600, $alice['average_resolution_time_seconds']);
        $this->assertSame(1, $data['data'][1]['current_open_tickets']);

        // operator filter narrows the overview
        $o = $this->api('overview', $this->range() + ['operator_ids' => $s['op2']->id])->json('data');
        $this->assertSame(1, $o['opened_tickets']);

        $filters = $this->api('filters')->assertOk()->json('data');
        $this->assertCount(3, $filters['operators']); // owner + 2 operators
        $this->assertSame($this->business->id, $filters['whatsapp_numbers'][0]['id']);
    }

    public function test_invalid_range_is_rejected(): void
    {
        $this->api('overview', ['from_date' => '2026-06-10', 'to_date' => '2026-06-01'])->assertStatus(400)
            ->assertJsonPath('success', false);
    }

    public function test_export_csv(): void
    {
        $this->seedInbox();
        $res = $this->api('export', $this->range() + ['export_type' => 'ticket_level'])->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('inbox-tickets.csv', $res->headers->get('Content-Disposition'));
        $lines = explode("\r\n", ltrim($res->getContent(), "\u{FEFF}"));
        $this->assertSame('Contact Name,Team,Operator Name,Ticket Status,Tags,Ticket Opened At,First Response Time,Resolved At,Resolution Time,Expired At', $lines[0]);
        $this->assertCount(5, $lines);
        $this->assertStringContainsString('1h 0m', $res->getContent());

        $ov = $this->api('export', $this->range() + ['export_type' => 'overview'])->assertOk()->getContent();
        $this->assertStringContainsString('Solved Tickets,2', $ov);
        $op = $this->api('export', $this->range() + ['export_type' => 'operator_performance'])->assertOk()->getContent();
        $this->assertStringContainsString('Alice', $op);
    }

    public function test_operator_role_is_forbidden(): void
    {
        [, , $token] = $this->createTenant(['operator']);
        $this->getJson('/api/v1/analytics/inbox/overview', $this->authHeaders($token))->assertStatus(403);
    }
}
