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
            'average_response_time_seconds' => $this->averageFirstResponse($b, $nowLocal->startOfDay()->subDays($days - 1)->utc()),
            'bot_conversations' => DB::table('conversations')->where('business_id', $b)
                ->where('resolved_at', '>=', $this->ts($since24h))->whereNull('resolved_by')->count(),
            'contacts_added_last_24_hours' => $this->contactsBetween($b, $since24h, $now),
            // Live inbox card: conversations still waiting on the team.
            'open_conversations' => DB::table('conversations')->where('business_id', $b)->whereIn('status', $openStatuses)->count(),
            'unassigned_conversations' => DB::table('conversations')->where('business_id', $b)->whereIn('status', $openStatuses)
                ->whereNull('assignee_id')->whereNull('team_id')->count(),
            'range' => $days.'d',
            'messages_by_day' => $this->messagesByDay($b, $nowLocal, $days),
        ] + $this->conversationsInRange($b, $nowLocal, $days) + [
            'messages_in_range' => $this->outboundInRange($b, $nowLocal->startOfDay()->subDays($days - 1)->utc()),
            'campaign_funnel' => $this->campaignFunnel($b, $nowLocal->startOfDay()->subDays($days - 1)->utc()),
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

    /**
     * Chats the customer wrote in during the range, and how many of them an AI agent or chatbot
     * answered without anyone on the team replying.
     */
    private function conversationsInRange(string $b, CarbonImmutable $nowLocal, int $days): array
    {
        $from = $nowLocal->startOfDay()->subDays($days - 1);
        $to = $nowLocal->endOfDay();
        $bucket = AnalyticsSupport::dayBucket('created_at', $nowLocal->getOffset());
        $flags = "MAX(CASE WHEN direction = 'inbound' THEN 1 ELSE 0 END) AS has_in,
            MAX(CASE WHEN direction = 'outbound' AND sender_type IN ('bot','ai') THEN 1 ELSE 0 END) AS has_bot,
            MAX(CASE WHEN direction = 'outbound' AND sender_type = 'user' THEN 1 ELSE 0 END) AS has_user";
        $sums = 'SUM(has_in) AS inbound, SUM(CASE WHEN has_in = 1 AND has_bot = 1 AND has_user = 0 THEN 1 ELSE 0 END) AS automated';
        $messages = fn () => DB::table('messages')->where('business_id', $b)->where('type', '<>', 'system')
            ->where('created_at', '>=', AnalyticsSupport::dbFrom($from))->where('created_at', '<=', AnalyticsSupport::dbTo($to));

        $total = DB::query()->fromSub($messages()->selectRaw("conversation_id, {$flags}")->groupBy('conversation_id'), 't')->selectRaw($sums)->first();
        $byDay = DB::query()->fromSub($messages()->selectRaw("{$bucket} AS day, conversation_id, {$flags}")->groupByRaw("{$bucket}, conversation_id"), 't')
            ->selectRaw("day, {$sums}")->groupBy('day')->get()->keyBy('day');

        return [
            'conversations_in_range' => (int) ($total->inbound ?? 0),
            'automated_conversations' => (int) ($total->automated ?? 0),
            'resolved_in_range' => DB::table('conversations')->where('business_id', $b)->where('resolved_at', '>=', $this->ts($from))->count(),
            'conversations_by_day' => array_map(fn ($date) => [
                'date' => $date,
                'total' => (int) ($byDay[$date]->inbound ?? 0),
                'automated' => (int) ($byDay[$date]->automated ?? 0),
            ], AnalyticsSupport::enumerateDates($from, $to)),
        ];
    }

    /** Outbound messages in the range by how far WhatsApp says they got. */
    private function outboundInRange(string $b, CarbonImmutable $from): array
    {
        $row = DB::table('messages')->where('business_id', $b)->where('direction', 'outbound')->where('type', '<>', 'system')
            ->where('created_at', '>=', $this->ts($from))
            ->selectRaw("SUM(CASE WHEN status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")->first();

        return ['sent' => (int) ($row->sent ?? 0), 'delivered' => (int) ($row->delivered ?? 0), 'failed' => (int) ($row->failed ?? 0)];
    }

    /** Broadcast messages sent in the range: sent → delivered → read → replied (people, not messages). */
    private function campaignFunnel(string $b, CarbonImmutable $from): array
    {
        $row = DB::table('campaign_contacts as cc')->where('cc.business_id', $b)->where('cc.sent_at', '>=', $this->ts($from))
            ->selectRaw("COUNT(*) AS sent,
                SUM(CASE WHEN cc.status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN cc.status = 'read' THEN 1 ELSE 0 END) AS opened,
                SUM(CASE WHEN EXISTS (SELECT 1 FROM conversations conv JOIN messages m ON m.conversation_id = conv.id
                    WHERE conv.contact_id = cc.contact_id AND m.direction = 'inbound' AND m.created_at >= cc.sent_at) THEN 1 ELSE 0 END) AS replied")
            ->first();

        return ['sent' => (int) ($row->sent ?? 0), 'delivered' => (int) ($row->delivered ?? 0), 'opened' => (int) ($row->opened ?? 0), 'replied' => (int) ($row->replied ?? 0)];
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
            ->where('conv.business_id', $b)->whereNull('conv.deleted_at')
            ->groupBy('conv.contact_id')
            ->selectRaw('conv.contact_id, MAX(m.created_at) AS last_at')
            ->orderByDesc('last_at')->limit($limit)->get();

        $out = [];
        foreach ($latest as $row) {
            $m = DB::table('messages as m')->join('conversations as conv', 'conv.id', '=', 'm.conversation_id')
                ->join('contacts as c', 'c.id', '=', 'conv.contact_id')
                ->where('conv.business_id', $b)->where('conv.contact_id', $row->contact_id)->whereNull('conv.deleted_at')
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

    /** Average wait for the team's first reply, measured like the inbox analytics page. */
    private function averageFirstResponse(string $b, CarbonImmutable $since): int
    {
        $diff = AnalyticsSupport::secondsDiff('c.first_response_at', 'COALESCE(c.assigned_at, c.created_at)');

        return AnalyticsSupport::toInt(DB::table('conversations as c')->where('c.business_id', $b)
            ->where('c.first_response_at', '>=', $this->ts($since))->selectRaw("AVG({$diff}) AS s")->value('s') ?? 0);
    }
}
