<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\DripRecipientMessage;
use App\Models\Message;
use App\Models\TrackedLink;
use App\Models\TrackedLinkClick;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Campaign counters and delivery-status sync (port of campaign-message-status.service and the
 * metric helpers of campaign.service). Every counter is derived from recipient rows, so a crashed
 * send or replayed job can never drift totals. Runs in the current tenant.
 */
class CampaignStatsService
{
    private const SENT = ['sent', 'delivered', 'read'];

    /**
     * Drip outcomes counted per CONTACT (a contact has one delivery row per step): reached = any step
     * sent; failed/skipped only when nothing reached them.
     *
     * @return array<string, array{sent_count:int,delivered_count:int,read_count:int,failed_count:int,skipped_count:int}>
     */
    public function dripOutcomes(array $campaignIds): array
    {
        if (! $campaignIds) {
            return [];
        }
        $in = implode(',', array_fill(0, count($campaignIds), '?'));
        $rows = DB::select("
            SELECT campaign_id,
                   SUM(reached) AS sent,
                   SUM(any_delivered) AS delivered,
                   SUM(any_read) AS read_count,
                   SUM(CASE WHEN reached = 0 AND any_failed = 1 THEN 1 ELSE 0 END) AS failed,
                   SUM(CASE WHEN reached = 0 AND any_failed = 0 AND any_skipped = 1 THEN 1 ELSE 0 END) AS skipped
            FROM (
                SELECT dr.campaign_id AS campaign_id,
                       MAX(CASE WHEN drm.status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS reached,
                       MAX(CASE WHEN drm.status IN ('delivered','read') THEN 1 ELSE 0 END) AS any_delivered,
                       MAX(CASE WHEN drm.status = 'read' THEN 1 ELSE 0 END) AS any_read,
                       MAX(CASE WHEN drm.status = 'failed' THEN 1 ELSE 0 END) AS any_failed,
                       MAX(CASE WHEN drm.status = 'skipped' THEN 1 ELSE 0 END) AS any_skipped
                FROM drip_recipients dr
                JOIN drip_recipient_messages drm ON drm.drip_recipient_id = dr.id
                WHERE dr.campaign_id IN ($in)
                GROUP BY dr.campaign_id, dr.id
            ) per_recipient
            GROUP BY campaign_id
        ", array_values($campaignIds));

        $out = [];
        foreach ($rows as $r) {
            $out[$r->campaign_id] = [
                'sent_count' => (int) $r->sent,
                'delivered_count' => (int) $r->delivered,
                'read_count' => (int) $r->read_count,
                'failed_count' => (int) $r->failed,
                'skipped_count' => (int) $r->skipped,
            ];
        }

        return $out;
    }

    /**
     * Computed per-campaign metrics (delivered / read / replied, plus sent/failed/skipped for drips).
     *
     * @param  Collection<int, Campaign>|array  $campaigns
     * @return array<string, array>
     */
    public function metrics($campaigns): array
    {
        $campaigns = collect($campaigns);
        $ids = $campaigns->pluck('id')->all();
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['delivered_count' => 0, 'read_count' => 0, 'replied_count' => 0];
        }
        if (! $ids) {
            return $out;
        }

        $delivery = CampaignContact::query()->whereIn('campaign_id', $ids)
            ->selectRaw("campaign_id, SUM(CASE WHEN status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered, SUM(CASE WHEN status = 'read' THEN 1 ELSE 0 END) AS read_count")
            ->groupBy('campaign_id')->get();
        foreach ($delivery as $row) {
            $out[$row->campaign_id]['delivered_count'] = (int) $row->delivered;
            $out[$row->campaign_id]['read_count'] = (int) $row->read_count;
        }

        foreach ($this->repliedCounts($ids) as $campaignId => $n) {
            $out[$campaignId]['replied_count'] = $n;
        }

        $dripIds = $campaigns->filter(fn ($c) => $c->drip_id)->pluck('id')->all();
        foreach ($this->dripOutcomes($dripIds) as $campaignId => $row) {
            $out[$campaignId] = array_merge($out[$campaignId], $row);
        }
        foreach ($this->dripRepliedCounts($dripIds) as $campaignId => $n) {
            $out[$campaignId]['replied_count'] = $n;
        }

        return $out;
    }

    /** Recipients who sent an inbound message after their campaign message went out. */
    public function repliedCounts(array $campaignIds): array
    {
        if (! $campaignIds) {
            return [];
        }

        return DB::table('campaign_contacts as cc')
            ->join('conversations as conv', function ($j) {
                $j->on('conv.contact_id', '=', 'cc.contact_id')->on('conv.business_id', '=', 'cc.business_id');
            })
            ->join('messages as m', function ($j) {
                $j->on('m.conversation_id', '=', 'conv.id')->where('m.direction', '=', 'inbound');
            })
            ->whereIn('cc.campaign_id', $campaignIds)
            ->whereNotNull('cc.sent_at')
            ->whereColumn('m.created_at', '>=', 'cc.sent_at')
            ->groupBy('cc.campaign_id')
            ->selectRaw('cc.campaign_id AS campaign_id, COUNT(DISTINCT cc.id) AS replied')
            ->pluck('replied', 'campaign_id')->map(fn ($v) => (int) $v)->all();
    }

    public function dripRepliedCounts(array $campaignIds): array
    {
        if (! $campaignIds) {
            return [];
        }

        return DB::table('drip_recipients as dr')
            ->join('drip_recipient_messages as drm', function ($j) {
                $j->on('drm.drip_recipient_id', '=', 'dr.id')->whereNotNull('drm.sent_at');
            })
            ->join('conversations as conv', function ($j) {
                $j->on('conv.contact_id', '=', 'dr.contact_id')->on('conv.business_id', '=', 'dr.business_id');
            })
            ->join('messages as m', function ($j) {
                $j->on('m.conversation_id', '=', 'conv.id')->where('m.direction', '=', 'inbound');
            })
            ->whereIn('dr.campaign_id', $campaignIds)
            ->whereColumn('m.created_at', '>=', 'drm.sent_at')
            ->groupBy('dr.campaign_id')
            ->selectRaw('dr.campaign_id AS campaign_id, COUNT(DISTINCT dr.id) AS replied')
            ->pluck('replied', 'campaign_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Website-link clicks per campaign: each timestamped click on the template's tracked links is
     * attributed to the campaign that most recently sent that template before the click.
     *
     * @param  Collection<int, Campaign>  $campaigns
     */
    public function websiteClicks(Collection $campaigns): array
    {
        $out = $campaigns->mapWithKeys(fn ($c) => [$c->id => 0])->all();
        $templateIds = $campaigns->pluck('message_template_id')->filter()->unique()->values()->all();
        if (! $templateIds) {
            return $out;
        }
        $linksByTemplate = TrackedLink::query()->whereIn('message_template_id', $templateIds)
            ->get(['id', 'message_template_id'])->groupBy('message_template_id')
            ->map(fn ($g) => $g->pluck('id')->all());
        if ($linksByTemplate->isEmpty()) {
            return $out;
        }

        $start = fn ($c) => $c->started_at ?? $c->published_at ?? $c->created_at;
        $siblings = Campaign::query()->whereIn('message_template_id', $templateIds)
            ->get(['id', 'message_template_id', 'started_at', 'published_at', 'created_at']);
        $nextStart = [];
        foreach ($siblings->groupBy('message_template_id') as $group) {
            $sorted = $group->sortBy(fn ($c) => $start($c)->getTimestamp())->values();
            foreach ($sorted as $i => $c) {
                $nextStart[$c->id] = isset($sorted[$i + 1]) ? $start($sorted[$i + 1]) : null;
            }
        }

        foreach ($campaigns as $c) {
            $linkIds = $linksByTemplate[$c->message_template_id] ?? [];
            if (! $linkIds) {
                continue;
            }
            $q = TrackedLinkClick::query()->whereIn('tracked_link_id', $linkIds)->where('clicked_at', '>=', $start($c));
            if ($nextStart[$c->id] ?? null) {
                $q->where('clicked_at', '<', $nextStart[$c->id]);
            }
            $out[$c->id] = $q->count();
        }

        return $out;
    }

    /** Recompute and store a campaign's counters from its recipient rows. */
    public function refreshStats(string $campaignId): ?Campaign
    {
        $campaign = Campaign::withTrashed()->find($campaignId);
        if (! $campaign) {
            return null;
        }

        if ($campaign->drip_id) {
            $counts = $this->dripOutcomes([$campaignId])[$campaignId]
                ?? ['sent_count' => 0, 'delivered_count' => 0, 'read_count' => 0, 'failed_count' => 0, 'skipped_count' => 0];
        } else {
            $row = CampaignContact::query()->where('campaign_id', $campaignId)->selectRaw("
                SUM(CASE WHEN status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN status = 'read' THEN 1 ELSE 0 END) AS read_count,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) AS skipped
            ")->first();
            $counts = [
                'sent_count' => (int) ($row->sent ?? 0),
                'delivered_count' => (int) ($row->delivered ?? 0),
                'read_count' => (int) ($row->read_count ?? 0),
                'failed_count' => (int) ($row->failed ?? 0),
                'skipped_count' => (int) ($row->skipped ?? 0),
            ];
        }

        Campaign::withTrashed()->whereKey($campaignId)->update($counts);

        return $campaign->fill($counts);
    }

    /**
     * Status webhook for an outbound message: move the matching campaign / drip recipient row to
     * sent/delivered/read/failed (never backwards), then re-tally the affected campaigns.
     *
     * @return string[] affected campaign ids
     */
    public function syncFromMessage(Message $message, string $status): array
    {
        if ($message->direction !== 'outbound') {
            return [];
        }
        $status = strtolower($status);
        if (! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return [];
        }

        return Tenant::run($message->business_id, function () use ($message, $status) {
            $match = function ($q) use ($message) {
                $q->where('message_id', $message->id);
                if ($message->wamid) {
                    $q->orWhere('meta_message_id', $message->wamid);
                }
            };
            $campaignIds = [];

            foreach (CampaignContact::query()->where($match)->get() as $row) {
                $this->applyStatus($row, $message, $status);
                $campaignIds[] = $row->campaign_id;
            }
            foreach (DripRecipientMessage::query()->where($match)->with('recipient:id,campaign_id')->get() as $row) {
                $this->applyStatus($row, $message, $status);
                if ($row->recipient) {
                    $campaignIds[] = $row->recipient->campaign_id;
                }
            }

            $campaignIds = array_values(array_unique($campaignIds));
            foreach ($campaignIds as $id) {
                $this->refreshStats($id);
            }

            return $campaignIds;
        });
    }

    /** Rank of a recipient status — a late "sent" webhook must not undo "read". */
    private function rank(string $status): int
    {
        return match ($status) {
            'read' => 4, 'delivered' => 3, 'sent' => 2, 'failed' => 1, default => 0,
        };
    }

    private function applyStatus(CampaignContact|DripRecipientMessage $row, Message $message, string $status): void
    {
        $current = (string) $row->status;
        if ($status !== 'failed' && $this->rank($status) <= $this->rank($current) && $current !== 'failed') {
            return;
        }
        if ($status === 'failed' && in_array($current, ['delivered', 'read'], true)) {
            return;
        }
        $now = now();
        $patch = ['status' => $status, 'message_id' => $row->message_id ?? $message->id];
        if ($message->wamid && ! $row->meta_message_id) {
            $patch['meta_message_id'] = $message->wamid;
        }
        if (in_array($status, ['delivered', 'read'], true)) {
            $patch['delivered_at'] = $row->delivered_at ?? $message->delivered_at ?? $now;
            $patch['sent_at'] = $row->sent_at ?? $message->sent_at ?? $now;
        }
        if ($status === 'read') {
            $patch['read_at'] = $row->read_at ?? $message->read_at ?? $now;
        }
        if ($status === 'sent') {
            $patch['sent_at'] = $row->sent_at ?? $message->sent_at ?? $now;
        }
        if ($status === 'failed') {
            $patch['failed_at'] = $now;
            $patch['error_code'] = $message->error_code;
            $patch['error_message'] = $message->error_message;
        }
        $row->update($patch);
    }
}
