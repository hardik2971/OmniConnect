<?php

namespace App\Services\Analytics;

use App\Models\Business;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Calling analytics (port of services/analytics/whatsapp-calls-analytics.service.ts).
 * Reads the core `calls` table (reference call.model columns: business_id, conversation_id, contact_id,
 * user_id, direction incoming|outgoing, status, started_at, answered_at, ended_at, duration_seconds).
 * When the table does not exist yet every method returns the zeroed/empty structure.
 * Query params: from_date, to_date, agent_ids (comma list or array), whatsapp_number_id.
 */
class WhatsAppCallsAnalyticsService
{
    private const CALL_TS = 'COALESCE(c.started_at, c.created_at)';

    private const CONNECTED = "(c.answered_at IS NOT NULL OR c.status IN ('answered','ended'))";

    private const AGENT_EXPR = 'COALESCE(c.user_id, conv.assignee_id)';

    private const CONV_JOIN = 'LEFT JOIN conversations conv ON conv.id = c.conversation_id';

    private ?bool $hasCalls = null;

    public function hasCallsTable(): bool
    {
        return $this->hasCalls ??= Schema::hasTable('calls');
    }

    public function parseFilters(array $q): array
    {
        $businessId = Tenant::idOrFail();
        [$from, $to, $zone] = AnalyticsSupport::parseRange($q, AnalyticsSupport::businessZone($businessId));

        return [
            'business_id' => $businessId,
            'from' => $from,
            'to' => $to,
            'zone' => $zone,
            'agent_ids' => AnalyticsSupport::idList($q['agent_ids'] ?? $q['agent_id'] ?? null),
            'whatsapp_number_id' => ! empty($q['whatsapp_number_id']) ? (string) $q['whatsapp_number_id'] : null,
        ];
    }

    private function quote(string $v): string
    {
        return DB::connection()->getPdo()->quote($v);
    }

    private function inRange(array $f): string
    {
        return self::CALL_TS.' BETWEEN '.$this->quote(AnalyticsSupport::dbFrom($f['from'])).' AND '.$this->quote(AnalyticsSupport::dbTo($f['to']));
    }

    private function agentIn(array $ids): string
    {
        return self::AGENT_EXPR.' IN ('.implode(',', array_map(fn ($id) => $this->quote($id), $ids)).')';
    }

    /** @return array{0: string, 1: string} [where, join] */
    private function baseWhere(array $f): array
    {
        $parts = ['c.business_id = '.$this->quote($f['business_id'])];
        $join = '';
        if ($f['agent_ids']) {
            $join = self::CONV_JOIN;
            $parts[] = $this->agentIn($f['agent_ids']);
        }

        return [implode(' AND ', $parts), $join];
    }

    private function metricColumns(): string
    {
        $ci = fn (string $c) => AnalyticsSupport::countIf($c);
        $conn = self::CONNECTED;

        return "COUNT(*) AS total_calls,
            {$ci("c.direction = 'outgoing'")} AS outbound_attempted,
            {$ci("c.direction = 'outgoing' AND {$conn}")} AS outbound_connected,
            {$ci("c.direction = 'incoming'")} AS total_inbound,
            {$ci("c.direction = 'incoming' AND {$conn}")} AS inbound_answered,
            {$ci("c.direction = 'incoming' AND c.status = 'missed'")} AS missed_calls,
            AVG(CASE WHEN {$conn} AND c.duration_seconds > 0 THEN c.duration_seconds END) AS avg_duration,
            SUM(CASE WHEN {$conn} AND c.duration_seconds > 0 THEN c.duration_seconds ELSE 0 END) AS total_duration";
    }

    // ── Overview ────────────────────────────────────────────────────────────

    public function overview(array $q): array
    {
        $f = $this->parseFilters($q);
        $row = [];
        if ($this->hasCallsTable()) {
            [$where, $join] = $this->baseWhere($f);
            $row = (array) (DB::selectOne("SELECT {$this->metricColumns()} FROM calls c {$join} WHERE {$where} AND {$this->inRange($f)}") ?? []);
        }
        $i = fn ($k) => AnalyticsSupport::toInt($row[$k] ?? 0);

        return [
            'total_call_volume' => $i('total_calls'),
            'outbound_attempted_calls' => $i('outbound_attempted'),
            'outbound_connected_calls' => $i('outbound_connected'),
            'inbound_answered_calls' => $i('inbound_answered'),
            'total_inbound_calls' => $i('total_inbound'),
            'missed_calls' => $i('missed_calls'),
            'average_call_duration_seconds' => $i('avg_duration'),
            'total_call_duration_seconds' => $i('total_duration'),
            'outbound_connection_rate' => AnalyticsSupport::rate($i('outbound_connected'), $i('outbound_attempted')),
            'inbound_missed_rate' => AnalyticsSupport::rate($i('missed_calls'), $i('total_inbound')),
        ];
    }

    // ── Charts ──────────────────────────────────────────────────────────────

    public function charts(array $q): array
    {
        $f = $this->parseFilters($q);
        $dates = AnalyticsSupport::enumerateDates($f['from'], $f['to']);
        $map = collect();
        if ($this->hasCallsTable()) {
            [$where, $join] = $this->baseWhere($f);
            $day = AnalyticsSupport::dayBucket(self::CALL_TS, $f['from']->getOffset());
            $map = collect(DB::select("SELECT {$day} AS d, {$this->metricColumns()} FROM calls c {$join}
                WHERE {$where} AND {$this->inRange($f)} GROUP BY d"))->map(fn ($r) => (array) $r)->keyBy('d');
        }
        $i = fn ($r, $k) => AnalyticsSupport::toInt($r[$k] ?? 0);

        $volume = $duration = $rates = [];
        foreach ($dates as $date) {
            $r = $map->get($date, []);
            $volume[] = [
                'date' => $date,
                'total_calls' => $i($r, 'total_calls'),
                'inbound_answered' => $i($r, 'inbound_answered'),
                'outbound_attempted' => $i($r, 'outbound_attempted'),
                'outbound_connected' => $i($r, 'outbound_connected'),
                'missed_calls' => $i($r, 'missed_calls'),
            ];
            $duration[] = [
                'date' => $date,
                'average_call_duration_seconds' => $i($r, 'avg_duration'),
                'total_call_duration_seconds' => $i($r, 'total_duration'),
            ];
            $rates[] = [
                'date' => $date,
                'outbound_connection_rate' => AnalyticsSupport::rate($i($r, 'outbound_connected'), $i($r, 'outbound_attempted')),
                'inbound_missed_rate' => AnalyticsSupport::rate($i($r, 'missed_calls'), $i($r, 'total_inbound')),
            ];
        }

        return ['call_volume_trend' => $volume, 'duration_trend' => $duration, 'connection_rate_trend' => $rates];
    }

    // ── Agent performance ───────────────────────────────────────────────────

    private const AGENT_SORT = [
        'agent_name' => 'agent_name',
        'total_calls_handled' => 'total_calls_handled',
        'outbound_attempted_calls' => 'outbound_attempted_calls',
        'outbound_connected_calls' => 'outbound_connected_calls',
        'inbound_answered_calls' => 'inbound_answered_calls',
        'missed_calls' => 'missed_calls',
        'average_call_duration_seconds' => 'average_call_duration_seconds',
        'total_call_duration_seconds' => 'total_call_duration_seconds',
        'outbound_connection_rate' => 'outbound_connection_rate',
        'last_call_at' => 'last_call_at',
    ];

    /** Accepts filters + search, page, limit (or per_page), sort_by, sort_order. */
    public function agentPerformance(array $q): array
    {
        $f = $this->parseFilters($q);
        $page = max(1, (int) ($q['page'] ?? 1));
        $limit = min(100, max(1, (int) ($q['limit'] ?? $q['per_page'] ?? 10)));
        if (! $this->hasCallsTable()) {
            return ['data' => [], 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => 0]];
        }

        $sort = self::AGENT_SORT[$q['sort_by'] ?? ''] ?? 'total_calls_handled';
        $order = strtolower((string) ($q['sort_order'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
        $agent = self::AGENT_EXPR;
        $where = 'c.business_id = '.$this->quote($f['business_id'])." AND {$agent} IS NOT NULL AND ".$this->inRange($f);
        if ($f['agent_ids']) {
            $where .= ' AND '.$this->agentIn($f['agent_ids']);
        }
        if (! empty($q['search'])) {
            $s = $this->quote('%'.$q['search'].'%');
            $where .= " AND (u.name LIKE {$s} OR u.email LIKE {$s})";
        }
        $ci = fn (string $c) => AnalyticsSupport::countIf($c);
        $conn = self::CONNECTED;
        $ts = self::CALL_TS;
        $offset = ($page - 1) * $limit;
        $from = "FROM calls c ".self::CONV_JOIN." JOIN users u ON u.id = {$agent} WHERE {$where}";

        $rows = DB::select("
            SELECT {$agent} AS agent_id, u.name AS agent_name, u.email AS agent_email,
                   COUNT(*) AS total_calls_handled,
                   {$ci("c.direction = 'outgoing'")} AS outbound_attempted_calls,
                   {$ci("c.direction = 'outgoing' AND {$conn}")} AS outbound_connected_calls,
                   {$ci("c.direction = 'incoming' AND {$conn}")} AS inbound_answered_calls,
                   {$ci("c.direction = 'incoming' AND c.status = 'missed'")} AS missed_calls,
                   AVG(CASE WHEN {$conn} AND c.duration_seconds > 0 THEN c.duration_seconds END) AS average_call_duration_seconds,
                   SUM(CASE WHEN {$conn} AND c.duration_seconds > 0 THEN c.duration_seconds ELSE 0 END) AS total_call_duration_seconds,
                   CASE WHEN {$ci("c.direction = 'outgoing'")} > 0
                        THEN ROUND({$ci("c.direction = 'outgoing' AND {$conn}")} * 100.0 / {$ci("c.direction = 'outgoing'")}, 2)
                        ELSE 0 END AS outbound_connection_rate,
                   MAX({$ts}) AS last_call_at
            {$from}
            GROUP BY {$agent}, u.name, u.email
            ORDER BY {$sort} {$order}, agent_name ASC
            LIMIT {$limit} OFFSET {$offset}");

        $total = (int) (DB::selectOne("SELECT COUNT(*) AS total FROM (SELECT {$agent} AS agent_id {$from} GROUP BY {$agent}) t")->total ?? 0);

        $data = array_map(function ($r) {
            $r = (array) $r;
            $i = fn ($k) => AnalyticsSupport::toInt($r[$k] ?? 0);

            return [
                'agent_id' => $r['agent_id'],
                'agent_name' => $r['agent_name'] ?? '',
                'agent_email' => $r['agent_email'] ?? '',
                'total_calls_handled' => $i('total_calls_handled'),
                'outbound_attempted_calls' => $i('outbound_attempted_calls'),
                'outbound_connected_calls' => $i('outbound_connected_calls'),
                'inbound_answered_calls' => $i('inbound_answered_calls'),
                'missed_calls' => $i('missed_calls'),
                'average_call_duration_seconds' => $i('average_call_duration_seconds'),
                'total_call_duration_seconds' => $i('total_call_duration_seconds'),
                'outbound_connection_rate' => round((float) ($r['outbound_connection_rate'] ?? 0), 2),
                'last_call_at' => $r['last_call_at'] ? AnalyticsSupport::iso($r['last_call_at']) : null,
            ];
        }, $rows);

        return ['data' => $data, 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total]];
    }

    // ── Call-level report ───────────────────────────────────────────────────

    public function callLevelReport(array $q): array
    {
        $f = $this->parseFilters($q);
        if (! $this->hasCallsTable()) {
            return [];
        }
        [$where, $join] = $this->baseWhere($f);
        $frontend = AnalyticsSupport::frontendUrl();
        $business = Business::query()->find($f['business_id']);
        $businessNumber = $business ? ($business->display_name ?: ($business->name ?: (string) $business->phone_number)) : '';

        $rows = DB::select("
            SELECT c.id, ct.name AS customer_name, ct.wa_id AS customer_phone, u.name AS agent_name,
                   c.direction, c.status, c.started_at, c.answered_at, c.ended_at, c.duration_seconds, c.conversation_id
            FROM calls c
            LEFT JOIN contacts ct ON ct.id = c.contact_id
            LEFT JOIN users u ON u.id = c.user_id
            {$join}
            WHERE {$where} AND {$this->inRange($f)}
            ORDER BY ".self::CALL_TS.' DESC');

        return array_map(fn ($r) => [
            'call_id' => $r->id,
            'customer_name' => $r->customer_name ?? '',
            'customer_phone' => $r->customer_phone ? '+'.ltrim((string) $r->customer_phone, '+') : '',
            'business_number' => $businessNumber,
            'agent_name' => $r->agent_name ?? '',
            'direction' => $r->direction ?? '',
            'status' => $r->status ?? '',
            'started_at' => AnalyticsSupport::iso($r->started_at),
            'answered_at' => AnalyticsSupport::iso($r->answered_at),
            'ended_at' => AnalyticsSupport::iso($r->ended_at),
            'duration' => AnalyticsSupport::formatDuration((int) ($r->duration_seconds ?? 0)),
            'conversation_link' => $r->conversation_id ? "{$frontend}/inbox?conversation={$r->conversation_id}" : '',
            'recording_url' => '',
            'summary' => '',
        ], $rows);
    }

    // ── CSV export ──────────────────────────────────────────────────────────

    /** @return array{csv: string, filename: string} export_type: overview | agent_performance | call_level (default). */
    public function export(array $q, ?string $type = null): array
    {
        $type ??= $q['export_type'] ?? 'call_level';
        $fmt = fn ($s) => AnalyticsSupport::formatDuration($s);

        if ($type === 'overview') {
            $o = $this->overview($q);
            $rows = [
                ['metric' => 'Total Call Volume', 'value' => $o['total_call_volume']],
                ['metric' => 'Outbound Attempted Calls', 'value' => $o['outbound_attempted_calls']],
                ['metric' => 'Outbound Connected Calls', 'value' => $o['outbound_connected_calls']],
                ['metric' => 'Inbound Answered Calls', 'value' => $o['inbound_answered_calls']],
                ['metric' => 'Missed Calls', 'value' => $o['missed_calls']],
                ['metric' => 'Average Call Duration', 'value' => $fmt($o['average_call_duration_seconds'])],
                ['metric' => 'Total Call Duration', 'value' => $fmt($o['total_call_duration_seconds'])],
                ['metric' => 'Outbound Connection Rate', 'value' => $o['outbound_connection_rate'].'%'],
                ['metric' => 'Inbound Missed Rate', 'value' => $o['inbound_missed_rate'].'%'],
            ];

            return ['csv' => AnalyticsSupport::toCsv([['key' => 'metric', 'label' => 'Metric'], ['key' => 'value', 'label' => 'Value']], $rows), 'filename' => 'whatsapp-calls-overview.csv'];
        }

        if ($type === 'agent_performance') {
            $data = $this->agentPerformance(array_merge($q, ['page' => 1, 'limit' => 100]))['data'];
            $rows = array_map(fn ($d) => $d + [
                'average_call_duration' => $fmt($d['average_call_duration_seconds']),
                'total_call_duration' => $fmt($d['total_call_duration_seconds']),
            ], $data);
            $headers = [
                ['key' => 'agent_name', 'label' => 'Agent Name'],
                ['key' => 'agent_email', 'label' => 'Agent Email'],
                ['key' => 'total_calls_handled', 'label' => 'Total Calls Handled'],
                ['key' => 'outbound_attempted_calls', 'label' => 'Outbound Attempted Calls'],
                ['key' => 'outbound_connected_calls', 'label' => 'Outbound Connected Calls'],
                ['key' => 'inbound_answered_calls', 'label' => 'Inbound Answered Calls'],
                ['key' => 'missed_calls', 'label' => 'Missed Calls'],
                ['key' => 'average_call_duration', 'label' => 'Avg Call Duration'],
                ['key' => 'total_call_duration', 'label' => 'Total Call Duration'],
                ['key' => 'outbound_connection_rate', 'label' => 'Outbound Connection Rate (%)'],
                ['key' => 'last_call_at', 'label' => 'Last Call At'],
            ];

            return ['csv' => AnalyticsSupport::toCsv($headers, $rows), 'filename' => 'whatsapp-calls-agent-performance.csv'];
        }

        $headers = [
            ['key' => 'call_id', 'label' => 'Call ID'],
            ['key' => 'customer_name', 'label' => 'Customer Name'],
            ['key' => 'customer_phone', 'label' => 'Customer Phone'],
            ['key' => 'business_number', 'label' => 'Business WhatsApp Number'],
            ['key' => 'agent_name', 'label' => 'Agent Name'],
            ['key' => 'direction', 'label' => 'Direction'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'started_at', 'label' => 'Started At'],
            ['key' => 'answered_at', 'label' => 'Answered At'],
            ['key' => 'ended_at', 'label' => 'Ended At'],
            ['key' => 'duration', 'label' => 'Duration'],
            ['key' => 'summary', 'label' => 'Summary'],
        ];

        return ['csv' => AnalyticsSupport::toCsv($headers, $this->callLevelReport($q)), 'filename' => 'whatsapp-calls.csv'];
    }

    // ── Filter option lists ─────────────────────────────────────────────────

    public function filters(array $q = []): array
    {
        $businessId = Tenant::idOrFail();
        $business = Business::query()->find($businessId);

        return [
            'agents' => AnalyticsSupport::members($businessId)->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name ?: $u->email, 'email' => $u->email, 'role' => AnalyticsSupport::firstRole($u->roles),
            ])->values()->all(),
            'whatsapp_numbers' => $business ? [[
                'id' => $business->id,
                'phone_number' => $business->phone_number,
                'name' => $business->display_name ?: ($business->name ?: 'WhatsApp Number'),
            ]] : [],
        ];
    }
}
