<?php

namespace Tests\Feature\Growth\Analytics;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Growth\GrowthTestCase;

class WhatsAppCallsAnalyticsTest extends GrowthTestCase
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
        return $this->getJson('/api/v1/analytics/whatsapp-calls/'.$path.'?'.http_build_query($q), $this->authHeaders());
    }

    public function test_calls_metrics(): void
    {
        if (! Schema::hasTable('calls')) {
            $this->markTestSkipped('calls table not present');
        }
        $agent = $this->makeOperator('Agent Ann');
        $conv = $this->makeConversation('919800000009', ['assignee_id' => $agent->id]);
        $call = fn (array $a) => DB::table('calls')->insert(array_merge([
            'id' => (string) Str::uuid(), 'business_id' => $this->business->id, 'conversation_id' => $conv->id,
            'contact_id' => $conv->contact_id, 'duration_seconds' => 0, 'created_at' => '2026-06-09 05:00:00', 'updated_at' => '2026-06-09 05:00:00',
        ], $a));
        $call(['direction' => 'outgoing', 'status' => 'ended', 'user_id' => $agent->id, 'started_at' => '2026-06-09 05:00:00', 'answered_at' => '2026-06-09 05:00:10', 'duration_seconds' => 120]);
        $call(['direction' => 'outgoing', 'status' => 'failed', 'user_id' => $agent->id, 'started_at' => '2026-06-09 06:00:00']);
        $call(['direction' => 'incoming', 'status' => 'missed', 'started_at' => '2026-06-10 03:00:00']);
        $call(['direction' => 'incoming', 'status' => 'ended', 'user_id' => $agent->id, 'started_at' => '2026-06-10 04:00:00', 'answered_at' => '2026-06-10 04:00:05', 'duration_seconds' => 60]);

        $o = $this->api('overview', $this->range())->assertOk()->json('data');
        $this->assertSame(4, $o['total_call_volume']);
        $this->assertSame(2, $o['outbound_attempted_calls']);
        $this->assertSame(1, $o['outbound_connected_calls']);
        $this->assertSame(1, $o['inbound_answered_calls']);
        $this->assertSame(1, $o['missed_calls']);
        $this->assertSame(90, $o['average_call_duration_seconds']);
        $this->assertSame(180, $o['total_call_duration_seconds']);
        $this->assertEquals(50, $o['outbound_connection_rate']);
        $this->assertEquals(50, $o['inbound_missed_rate']);

        $charts = $this->api('charts', $this->range())->json('data');
        $this->assertSame([0, 2, 2], array_column($charts['call_volume_trend'], 'total_calls'));

        $perf = $this->api('agent-performance', $this->range())->json('data');
        $this->assertSame(1, $perf['pagination']['total']); // missed call attributed to the conversation assignee
        $this->assertSame(4, $perf['data'][0]['total_calls_handled']);
        $this->assertEquals(50, $perf['data'][0]['outbound_connection_rate']);

        $csv = $this->api('export', $this->range() + ['export_type' => 'call_level'])->assertOk()->getContent();
        $this->assertStringContainsString('Call ID,Customer Name', $csv);
        $this->assertSame(5, count(explode("\r\n", $csv)));
        $this->assertCount(2, $this->api('filters')->json('data.agents'));
    }

    public function test_empty_structure_without_calls_table(): void
    {
        Schema::dropIfExists('calls');

        $o = $this->api('overview', $this->range())->assertOk()->json('data');
        $this->assertSame(0, $o['total_call_volume']);
        $this->assertEquals(0, $o['outbound_connection_rate']);
        $charts = $this->api('charts', $this->range())->assertOk()->json('data');
        $this->assertCount(3, $charts['call_volume_trend']);
        $this->assertSame(0, $charts['call_volume_trend'][0]['total_calls']);
        $this->api('agent-performance', $this->range())->assertOk()->assertJsonPath('data.data', [])->assertJsonPath('data.pagination.total', 0);
        $csv = $this->api('export', $this->range())->assertOk()->getContent();
        $this->assertStringContainsString('Call ID', $csv);
    }
}
