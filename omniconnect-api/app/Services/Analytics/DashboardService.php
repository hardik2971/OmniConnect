<?php

namespace App\Services\Analytics;

use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Home dashboard overview (port of services/dashboard.service.ts). Contacts / messages /
 * conversations come from the core tables; campaign figures read sub-agent A's `campaigns`,
 * `campaign_contacts` and `drip_recipients` tables when they exist (zeros otherwise).
 * Calendar boundaries (month / week starts) are computed in the business timezone.
 */
class DashboardService
{
    /** Range tabs on the home page → days covered by `messages_by_day`. */
    public const RANGES = ['7d' => 7, '30d' => 30, '90d' => 90];

    /** Normalises "7d" / "7" / 7 to a supported number of days (default 7). */
    public static function rangeDays(mixed $range): int
    {
        $key = is_numeric($range) ? ((int) $range).'d' : strtolower(trim((string) $range));

        return self::RANGES[$key] ?? 7;
    }

    public function overview(?string $range = null): array
    {
        $b = Tenant::idOrFail();
        $zone = AnalyticsSupport::businessZone($b);
        $nowLocal = CarbonImmutable::now($zone);
        $now = $nowLocal->utc()->addSecond(); // exclusive upper bound that still includes "now"
        $monthStart = $nowLocal->startOfMonth()->utc();
        $lastMonthStart = $nowLocal->startOfMonth()->subMonthNoOverflow()->utc();
        $weekStart = $nowLocal->startOfWeek(CarbonImmutable::MONDAY)->utc();
        $lastWeekStart = $nowLocal->startOfWeek(CarbonImmutable::MONDAY)->subWeek()->utc();
        $since24h = $now->subDay();

        $days = self::rangeDays($range);
        $live = $this->campaignCount($b, ['sending']);
        $openStatuses = ['open', 'pending'];
        $scheduled = $this->campaignCount($b, ['scheduled']);

        return [
            'total_contacts' => DB::table('contacts')->where('business_id', $b)->count(),
            'contacts_added_this_month' => $this->contactsBetween($b, $monthStart, $now),
            'contacts_added_last_month' => $this->contactsBetween($b, $lastMonthStart, $monthStart),
            'messages_sent' => $this->messagesSent($b),
            'messages_sent_this_week' => $this->messagesSent($b, $weekStart, $now),
            'messages_sent_last_week' => $this->messagesSent($b, $lastWeekStart, $weekStart),
            'live_campaigns' => $live,
            'scheduled_campaigns' => $scheduled,
            'active_campaigns' => $live + $scheduled,
            'response_rate' => $this->responseRate($b, CarbonImmutable::createFromTimestampUTC(0), $now),
            'response_rate_last_week' => $this->responseRate($b, $lastWeekStart, $weekStart),
            'recent_messages' => $this->recentMessages($b, $since24h),
            'campaigns' => $this->campaignResults($b),
            'average_response_time_seconds' => $this->averageResponseTime($b, $since24h),
            'bot_conversations' => DB::table('conversations')->where('business_id', $b)
                ->where('resolved_at', '>=', $this->ts($since24h))->whereNull('resolved_by')->count(),
            'contacts_added_last_24_hours' => $this->contactsBetween($b, $since24h, $now),
            // Live inbox card: conversations still waiting on the team.
            'open_conversations' => DB::table('conversations')->where('business_id', $b)->whereIn('status', $openStatuses)->count(),
            'unassigned_conversations' => DB::table('conversations')->where('business_id', $b)->whereIn('status', $openStatuses)
                ->whereNull('assignee_id')->whereNull('team_id')->count(),
            'range' => $days.'d',
            'messages_by_day' => $this->messagesByDay($b, $nowLocal, $days),
        ];
    }

    /**
     * Sent (outbound) and received (inbound) messages per business-local day for the last $days days,
     * today included; days without traffic are zero-filled so the chart has a continuous axis.
     *
     * @return list<array{date: string, sent: int, received: int}>
     */
    public function messagesByDay(string $b, CarbonImmutable $nowLocal, int $days): array
    {
        $from = $nowLocal->startOfDay()->subDays($days - 1);
        $to = $nowLocal->endOfDay();
        $bucket = AnalyticsSupport::dayBucket('created_at', $nowLocal->getOffset());
        $rows = DB::table('messages')->where('business_id', $b)
            ->where('created_at', '>=', AnalyticsSupport::dbFrom($from))->where('created_at', '<=', AnalyticsSupport::dbTo($to))
            ->selectRaw("{$bucket} AS day, direction, COUNT(*) AS n")
            ->groupByRaw("{$bucket}, direction")->get();

        $out = [];
        foreach (AnalyticsSupport::enumerateDates($from, $to) as $date) {
            $out[$date] = ['date' => $date, 'sent' => 0, 'received' => 0];
        }
        foreach ($rows as $r) {
            if (! isset($out[$r->day])) {
                continue;
            }
            $out[$r->day][$r->direction === 'outbound' ? 'sent' : 'received'] += (int) $r->n;
        }

        return array_values($out);
    }

    /** New contacts in [from, to) — also used by the account report. */
    public function contactsBetween(string $businessId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return DB::table('contacts')->where('business_id', $businessId)
            ->where('created_at', '>=', $this->ts($from))->where('created_at', '<', $this->ts($to))->count();
    }

    private function ts(CarbonImmutable $d): string
    {
        return $d->utc()->format('Y-m-d H:i:s');
    }

    private function messagesSent(string $b, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): int
    {
        return DB::table('messages')->where('business_id', $b)->where('direction', 'outbound')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $this->ts($from)))
            ->when($to, fn ($q) => $q->where('created_at', '<', $this->ts($to)))
            ->count();
    }

    private function campaignCount(string $b, array $statuses): int
    {
        if (! Schema::hasTable('campaigns')) {
            return 0;
        }

        return DB::table('campaigns')->where('business_id', $b)->whereIn('status', $statuses)
            ->when(Schema::hasColumn('campaigns', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->count();
    }

    /** Last 4 published campaigns with open / reply rates. */
    private function campaignResults(string $b, int $limit = 4): array
    {
        if (! Schema::hasTable('campaigns')) {
            return [];
        }
        $campaigns = DB::table('campaigns')->where('business_id', $b)
            ->when(Schema::hasColumn('campaigns', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->orderByRaw('CASE WHEN published_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('published_at')->orderByDesc('created_at')
            ->limit($limit)->get(['id', 'name', 'status', 'sent_count', 'read_count', 'started_at', 'completed_at']);
        $ids = $campaigns->pluck('id')->all();
        $replied = [];

        if ($ids && Schema::hasTable('campaign_contacts')) {
            DB::table('campaign_contacts as cc')
                ->join('conversations as conv', fn ($j) => $j->on('conv.contact_id', '=', 'cc.contact_id')->on('conv.business_id', '=', 'cc.business_id'))
                ->join('messages as m', fn ($j) => $j->on('m.conversation_id', '=', 'conv.id')->where('m.direction', '=', 'inbound'))
                ->whereIn('cc.campaign_id', $ids)->whereNotNull('cc.sent_at')
                ->whereColumn('m.created_at', '>=', 'cc.sent_at')
                ->groupBy('cc.campaign_id')
                ->selectRaw('cc.campaign_id, COUNT(DISTINCT cc.id) AS replied')
                ->get()->each(function ($r) use (&$replied) {
                    $replied[$r->campaign_id] = (int) $r->replied;
                });
        }
        if ($ids && Schema::hasTable('drip_recipients')) {
            DB::table('drip_recipients as dr')
                ->join('campaigns as c', 'c.id', '=', 'dr.campaign_id')
                ->join('conversations as conv', fn ($j) => $j->on('conv.contact_id', '=', 'dr.contact_id')->on('conv.business_id', '=', 'dr.business_id'))
                ->join('messages as m', fn ($j) => $j->on('m.conversation_id', '=', 'conv.id')->where('m.direction', '=', 'inbound'))
                ->whereIn('dr.campaign_id', $ids)->whereNotNull('c.started_at')
                ->whereColumn('m.created_at', '>=', 'c.started_at')
                ->where(fn ($q) => $q->whereNull('c.completed_at')->orWhereColumn('m.created_at', '<=', 'c.completed_at'))
                ->groupBy('dr.campaign_id')
                ->selectRaw('dr.campaign_id, COUNT(DISTINCT dr.id) AS replied')
                ->get()->each(function ($r) use (&$replied) {
                    $replied[$r->campaign_id] = (int) $r->replied;
                });
        }

        return $campaigns->map(function ($c) use ($replied) {
            $sent = (int) $c->sent_count;
            $opened = (int) $c->read_count;
            $rep = $replied[$c->id] ?? 0;
            $openRate = $sent > 0 ? (int) round($opened / $sent * 100) : 0;

            return [
                'id' => $c->id,
                'name' => $c->name ?? 'Untitled campaign',
                'status' => strtolower((string) $c->status),
                'sent' => $sent,
                'opened' => $opened,
                'replied' => $rep,
                'open_rate' => $openRate,
                'reply_rate' => $sent > 0 ? (int) round($rep / $sent * 100) : 0,
                'progress_percent' => $openRate,
            ];
        })->values()->all();
    }

    /** Latest activity grouped by contact (one row per contact, newest first). */
    private function recentMessages(string $b, CarbonImmutable $since, int $limit = 6): array
    {
        $latest = DB::table('messages as m')->join('conversations as conv', 'conv.id', '=', 'm.conversation_id')
            ->where('conv.business_id', $b)
            ->groupBy('conv.contact_id')
            ->selectRaw('conv.contact_id, MAX(m.created_at) AS last_at')
            ->orderByDesc('last_at')->limit($limit)->get();

        $out = [];
        foreach ($latest as $row) {
            $m = DB::table('messages as m')->join('conversations as conv', 'conv.id', '=', 'm.conversation_id')
                ->join('contacts as c', 'c.id', '=', 'conv.contact_id')
                ->where('conv.business_id', $b)->where('conv.contact_id', $row->contact_id)
                ->orderByDesc('m.created_at')
                ->first(['m.id', 'm.conversation_id', 'm.direction', 'm.status', 'm.type', 'm.text', 'm.created_at', 'c.name', 'c.wa_id']);
            if (! $m) {
                continue;
            }
            $count = DB::table('messages as m')->join('conversations as conv', 'conv.id', '=', 'm.conversation_id')
                ->where('conv.business_id', $b)->where('conv.contact_id', $row->contact_id)
                ->where('m.created_at', '>=', $this->ts($since))->count();

            $out[] = [
                'id' => $m->id,
                'conversation_id' => $m->conversation_id,
                'contact_id' => $row->contact_id,
                'contact_name' => $m->name ?? 'Unknown Contact',
                'contact_phone' => $m->wa_id ? '+'.$m->wa_id : '',
                'direction' => $m->direction,
                'status' => $m->status ?? 'sent',
                'type' => $m->type,
                'text' => $m->text !== null ? mb_substr((string) $m->text, 0, 160) : null,
                'created_at' => AnalyticsSupport::iso($m->created_at),
                'recent_message_count' => max(1, $count),
            ];
        }

        return $out;
    }

    /** % of outbound messages in the window followed by an inbound reply in the same conversation. */
    private function responseRate(string $b, CarbonImmutable $since, CarbonImmutable $until): float
    {
        $row = DB::selectOne("
            SELECT COUNT(*) AS total_out,
                   SUM(CASE WHEN EXISTS (
                       SELECT 1 FROM messages m_in
                       WHERE m_in.conversation_id = m_out.conversation_id
                         AND m_in.direction = 'inbound' AND m_in.created_at > m_out.created_at
                   ) THEN 1 ELSE 0 END) AS replied_out
            FROM messages m_out
            WHERE m_out.business_id = ? AND m_out.direction = 'outbound'
              AND m_out.created_at >= ? AND m_out.created_at < ?",
            [$b, $this->ts($since), $this->ts($until)]);

        $total = (int) ($row->total_out ?? 0);
        if ($total <= 0) {
            return 0.0;
        }

        return min(100.0, round(((int) $row->replied_out) / $total * 1000) / 10);
    }

    /** Average OUT → next IN reply gap for outbound messages sent in the last 24 hours. */
    private function averageResponseTime(string $b, CarbonImmutable $since): int
    {
        $diff = AnalyticsSupport::secondsDiff('m_in.created_at', 'm_out.created_at');
        $row = DB::selectOne("
            SELECT AVG({$diff}) AS avg_seconds
            FROM messages m_out
            JOIN messages m_in ON m_in.conversation_id = m_out.conversation_id
             AND m_in.direction = 'inbound'
             AND m_in.created_at > m_out.created_at
             AND m_in.created_at >= ?
             AND m_in.created_at = (
                 SELECT MIN(m2.created_at) FROM messages m2
                 WHERE m2.conversation_id = m_out.conversation_id AND m2.direction = 'inbound' AND m2.created_at > m_out.created_at)
            WHERE m_out.business_id = ? AND m_out.direction = 'outbound' AND m_out.created_at >= ?",
            [$this->ts($since), $b, $this->ts($since)]);

        return AnalyticsSupport::toInt($row->avg_seconds ?? 0);
    }
}
