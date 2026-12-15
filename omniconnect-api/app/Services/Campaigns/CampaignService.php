<?php

namespace App\Services\Campaigns;

use App\Jobs\Campaigns\DispatchCampaign;
use App\Jobs\Campaigns\EnrollDripCampaign;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Drip;
use App\Models\DripRecipient;
use App\Models\DripRecipientMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ContactText;
use App\Support\Tenant;
use App\Support\Timezones;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Campaign CRUD, audience → recipients, send-now / schedule, overview widgets, CSV export and the
 * insights recipients list (port of campaign.service + campaign.controller). All in the current tenant.
 */
class CampaignService
{
    public const SORTABLE = ['name', 'created_at', 'updated_at', 'status', 'scheduled_at'];

    public const CONSECUTIVE_DAYS_WINDOW = 7;

    public const STATUS_LABELS = [
        'draft' => 'Draft', 'scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Completed',
        'paused' => 'Paused', 'cancelled' => 'Cancelled', 'failed' => 'Failed',
    ];

    public function __construct(
        private AudienceResolver $audience,
        private CampaignStatsService $stats,
    ) {}

    // ── validation ────────────────────────────────────────────────────────────

    public static function createRules(): array
    {
        $tenant = fn (string $table) => Rule::exists($table, 'id')->where('business_id', Tenant::id());

        return [
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'channel' => ['sometimes', Rule::in(['whatsapp'])],
            'campaign_type' => ['sometimes', Rule::in([Campaign::TYPE_SINGLE_SEND, Campaign::TYPE_DRIP])],
            'drip_id' => ['nullable', 'required_if:campaign_type,drip', 'uuid', $tenant('drips')],
            'audience_type' => ['sometimes', Rule::in(Campaign::AUDIENCE_TYPES)],
            'segment_id' => ['nullable', 'required_if:audience_type,segment', 'uuid', $tenant('segments')],
            'contact_ids' => ['sometimes', 'array', 'max:100000'],
            'contact_ids.*' => ['string', 'uuid'],
            'tag_ids' => ['nullable', 'required_if:audience_type,tags', 'array'],
            'tag_ids.*' => ['string', 'uuid'],
            'reach_method' => ['sometimes', Rule::in([Campaign::REACH_TEMPLATE, Campaign::REACH_SESSION_MESSAGE])],
            'message_template_id' => ['nullable', 'required_if:reach_method,template', 'uuid', $tenant('message_templates')],
            'template_language' => ['sometimes', 'nullable', 'string', 'min:1', 'max:10'],
            'template_variables' => ['sometimes', 'nullable', 'array'],
            'message_body' => ['nullable', 'required_if:reach_method,session_message', 'string', 'max:4096', function ($attribute, $value, $fail) {
                if ($problem = ContactText::problem((string) $value)) {
                    $fail($problem);
                }
            }],
            'schedule_type' => ['sometimes', 'nullable', Rule::in(['send_now', 'scheduled', 'now', 'later'])], // now|later = UI aliases
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', Timezones::rule()],
            'auto_retry_enabled' => ['sometimes', 'boolean'],
            'auto_retry_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'sms_fallback_enabled' => ['sometimes', 'boolean'],
        ];
    }

    public static function updateRules(): array
    {
        $rules = self::createRules();
        $rules['name'] = ['sometimes', 'string', 'max:255', 'regex:/\S/'];
        foreach (['drip_id', 'segment_id', 'message_template_id', 'tag_ids', 'message_body'] as $key) {
            $rules[$key] = array_values(array_filter($rules[$key], fn ($r) => ! is_string($r) || ! str_starts_with($r, 'required_if')));
        }

        return $rules;
    }

    public static function audienceRules(): array
    {
        return [
            'audience_type' => ['required', Rule::in(Campaign::AUDIENCE_TYPES)],
            'channel' => ['sometimes', Rule::in(['whatsapp'])],
            'segment_id' => ['nullable', 'string'],
            'contact_ids' => ['sometimes', 'array'],
            'contact_ids.*' => ['string'],
            'tag_ids' => ['sometimes', 'nullable', 'array'],
            'tag_ids.*' => ['string'],
        ];
    }

    // ── queries ───────────────────────────────────────────────────────────────

    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        [$sort, $order] = $this->parseSort($filters);
        $perPage = min(max($perPage, 1), 100);
        $page = max(1, (int) ($filters['page'] ?? 1));

        return $this->filteredQuery($filters)->with(['messageTemplate', 'segment:id,name', 'drip:id,name'])
            ->orderBy($sort, $order)->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findOrFail(string $id): Campaign
    {
        return Campaign::query()->with(['messageTemplate', 'segment:id,name', 'drip.messages.messageTemplate'])->findOrFail($id);
    }

    /** Same search / status / type / channel / created_at range filters for list, stats and export. */
    public function filteredQuery(array $filters): Builder
    {
        $q = Campaign::query();
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
        }
        if (! empty($filters['status'])) {
            is_array($filters['status']) ? $q->whereIn('status', $filters['status']) : $q->where('status', $filters['status']);
        }
        $type = $filters['type'] ?? $filters['campaign_type'] ?? null;
        if (! empty($type)) {
            $q->where('campaign_type', $type);
        }
        if (! empty($filters['channel'])) {
            $q->where('channel', $filters['channel']);
        }
        if (! empty($filters['from']) && ($from = $this->parseDate($filters['from']))) {
            $q->where('created_at', '>=', $from);
        }
        if (! empty($filters['to']) && ($to = $this->parseDate($filters['to']))) {
            $q->where('created_at', '<=', $to);
        }

        return $q;
    }

    // ── create / update / delete ──────────────────────────────────────────────

    public function create(array $data, ?User $actor): Campaign
    {
        $data = $this->nullifyEmptyIds($data);
        $type = $data['campaign_type'] ?? Campaign::TYPE_SINGLE_SEND;

        if ($type === Campaign::TYPE_DRIP) {
            $drip = Drip::query()->find($data['drip_id'] ?? null);
            if (! $drip || ! $drip->is_active) {
                throw new CampaignException('Drip template not found.', 404);
            }
        } elseif (($data['reach_method'] ?? null) === Campaign::REACH_TEMPLATE) {
            $template = MessageTemplate::query()->find($data['message_template_id'] ?? null);
            if (! $template || ! self::isTemplateEligible($template)) {
                throw new CampaignException('Message template not found.', 404);
            }
        }

        return DB::transaction(function () use ($data, $type, $actor) {
            $contactIds = $data['contact_ids'] ?? null;
            unset($data['contact_ids']);
            $campaign = new Campaign(array_merge($data, [
                'name' => $this->normalizeName($data['name'] ?? null),
                'campaign_type' => $type,
                'drip_id' => $type === Campaign::TYPE_DRIP ? ($data['drip_id'] ?? null) : null,
                'status' => Campaign::STATUS_DRAFT,
                'channel' => $data['channel'] ?? 'whatsapp',
            ]));
            $campaign->user_id = $actor?->id;
            $campaign->save();
            if ($contactIds !== null) {
                $this->replaceContactList($campaign, $contactIds);
            }

            return $this->findOrFail($campaign->id);
        });
    }

    public function update(Campaign $campaign, array $data): Campaign
    {
        if ($campaign->status !== Campaign::STATUS_DRAFT) {
            throw new CampaignException('Only draft campaigns can be updated.');
        }
        $data = $this->nullifyEmptyIds($data);
        if (array_key_exists('name', $data)) {
            $data['name'] = $this->normalizeName($data['name']);
        }
        if (array_key_exists('campaign_type', $data) && $data['campaign_type'] !== Campaign::TYPE_DRIP) {
            $data['drip_id'] = null;
        }
        if (! empty($data['message_template_id'])) {
            $template = MessageTemplate::query()->find($data['message_template_id']);
            if (! $template || ! self::isTemplateEligible($template)) {
                throw new CampaignException('Message template not found.', 404);
            }
        }
        if (! empty($data['drip_id'])) {
            $drip = Drip::query()->find($data['drip_id']);
            if (! $drip || ! $drip->is_active) {
                throw new CampaignException('Drip template not found.', 404);
            }
        }

        return DB::transaction(function () use ($campaign, $data) {
            $contactIds = $data['contact_ids'] ?? null;
            unset($data['contact_ids']);
            $campaign->fill($data)->save();
            if ($contactIds !== null) {
                $this->replaceContactList($campaign, $contactIds);
            }

            return $this->findOrFail($campaign->id);
        });
    }

    public function delete(Campaign $campaign): void
    {
        if (in_array($campaign->status, [Campaign::STATUS_SENT, Campaign::STATUS_CANCELLED, Campaign::STATUS_FAILED], true)) {
            $campaign->delete(); // recipient rows stay: the daily sending limit counts them

            return;
        }
        if (! in_array($campaign->status, [Campaign::STATUS_DRAFT, Campaign::STATUS_SCHEDULED], true)) {
            throw new CampaignException("A campaign that is sending or paused can't be deleted. Cancel it first.");
        }
        DB::transaction(function () use ($campaign) {
            CampaignContact::query()->where('campaign_id', $campaign->id)->delete();
            DripRecipient::query()->where('campaign_id', $campaign->id)->delete();
            $campaign->delete();
        });
    }

    // ── audience → recipients ─────────────────────────────────────────────────

    public function audienceSpec(Campaign $campaign): array
    {
        return [
            'audience_type' => $campaign->audience_type,
            'segment_id' => $campaign->segment_id,
            'tag_ids' => $campaign->tag_ids ?? [],
            'contact_ids' => $campaign->audience_type === 'contact_list'
                ? CampaignContact::query()->where('campaign_id', $campaign->id)->pluck('contact_id')->all()
                : [],
        ];
    }

    /** Re-resolve the audience into fresh pending campaign_contacts rows; returns the recipient count. */
    public function syncRecipientsFromAudience(Campaign $campaign): int
    {
        $ids = $this->audience->eligibleContactIds($this->audienceSpec($campaign));
        $this->replaceContactList($campaign, $ids);

        return count($ids);
    }

    public function audienceCounts(array $spec): array
    {
        return $this->audience->counts($spec);
    }

    public function invalidContactIds(array $spec): array
    {
        return $this->audience->invalidContactIds($spec);
    }

    // ── send now / schedule ───────────────────────────────────────────────────

    public function sendNow(Campaign $c, ?User $actor): Campaign
    {
        if (! in_array($c->status, [Campaign::STATUS_DRAFT, Campaign::STATUS_SCHEDULED], true)) {
            throw new CampaignException('Campaign cannot be sent in current status.');
        }
        $this->assertTemplateApproved($c);
        $this->assertChannelConnected($c);
        if ($this->isWritten($c) && ! $this->audience->windowOpenCount($this->audience->eligibleContactIds($this->audienceSpec($c)))) {
            throw new CampaignException('Nobody in this audience wrote to you in the last 24 hours, so WhatsApp would refuse this message. Use an approved template instead.');
        }
        if ($c->status === Campaign::STATUS_DRAFT) {
            // A scheduled campaign was already counted when it was published.
            $this->assertCampaignQuota($c);
        }

        if ($c->isDrip()) {
            app(DripCampaignService::class)->sendNow($c);
            EnrollDripCampaign::dispatch($c->business_id, $c->id);

            return $this->findOrFail($c->id);
        }

        DB::transaction(function () use ($c) {
            $count = $this->syncRecipientsFromAudience($c);
            if (! $count) {
                throw new CampaignException('No eligible contacts found for this campaign audience.');
            }
            $now = now();
            $c->update(array_merge($this->zeroCounters(), [
                'schedule_type' => 'send_now', 'scheduled_at' => null, 'status' => Campaign::STATUS_SENDING,
                'published_at' => $now, 'started_at' => $now, 'completed_at' => null, 'total_recipients' => $count,
            ]));
        });

        DispatchCampaign::dispatch($c->business_id, $c->id);

        return $this->findOrFail($c->id);
    }

    public function schedule(Campaign $c, string $scheduledAt, ?string $timezone, ?User $actor): Campaign
    {
        if ($c->status !== Campaign::STATUS_DRAFT) {
            throw new CampaignException('Only draft campaigns can be scheduled.');
        }
        $timezone = Timezones::normalize($timezone);
        $this->assertTemplateApproved($c);

        $at = $this->parseDate($scheduledAt, $timezone);
        if (! $at) {
            throw new CampaignException('scheduled_at must be a valid date-time.');
        }
        if ($at->lessThanOrEqualTo(now())) {
            throw new CampaignException('scheduled_at must be in the future.');
        }
        $this->assertCampaignQuota($c);

        if ($c->isDrip()) {
            app(DripCampaignService::class)->schedule($c, $at, $timezone);

            return $this->findOrFail($c->id);
        }

        DB::transaction(function () use ($c, $at, $timezone) {
            $count = $this->syncRecipientsFromAudience($c);
            if (! $count) {
                throw new CampaignException('No eligible contacts found for this campaign audience.');
            }
            $c->update(array_merge($this->zeroCounters(), [
                'schedule_type' => 'scheduled', 'scheduled_at' => $at, 'timezone' => $timezone ?: $c->timezone,
                'status' => Campaign::STATUS_SCHEDULED, 'published_at' => now(), 'total_recipients' => $count,
            ]));
        });

        return $this->findOrFail($c->id);
    }

    /**
     * Scheduled → draft: clears the send time and frees the monthly quota slot. The pending recipient rows stay:
     * for a contact_list audience they are the audience, and every other audience is re-resolved on the next send.
     */
    public function unschedule(Campaign $c): Campaign
    {
        if ($c->status !== Campaign::STATUS_SCHEDULED) {
            throw new CampaignException('Only scheduled campaigns can be unscheduled.');
        }
        // Conditional, so a campaign the scheduler has just claimed for sending is never pulled back.
        $moved = Campaign::query()->whereKey($c->id)->where('status', Campaign::STATUS_SCHEDULED)
            ->update(['status' => Campaign::STATUS_DRAFT, 'schedule_type' => null, 'scheduled_at' => null, 'published_at' => null]);
        if (! $moved) {
            throw new CampaignException('This campaign has already started sending.');
        }

        return $this->findOrFail($c->id);
    }

    /**
     * Start every scheduled campaign whose time has come (all tenants). Called each minute by the
     * scheduler; claiming scheduled → sending first means a tick can never dispatch one twice.
     */
    public static function dispatchDue(): int
    {
        $due = Campaign::query()->withoutGlobalScope('business')
            ->where('status', Campaign::STATUS_SCHEDULED)->where('scheduled_at', '<=', now())
            ->limit(500)->get(['id', 'business_id', 'campaign_type']);

        $started = 0;
        foreach ($due as $c) {
            Tenant::run($c->business_id, function () use ($c, &$started) {
                $claimed = Campaign::query()->whereKey($c->id)->where('status', Campaign::STATUS_SCHEDULED)
                    ->update(['status' => Campaign::STATUS_SENDING, 'started_at' => now()]);
                if (! $claimed) {
                    return;
                }
                $started++;
                $c->campaign_type === Campaign::TYPE_DRIP
                    ? EnrollDripCampaign::dispatch($c->business_id, $c->id)
                    : DispatchCampaign::dispatch($c->business_id, $c->id);
            });
        }

        return $started;
    }

    // ── overview widgets ──────────────────────────────────────────────────────

    public function overviewLimits(): array
    {
        $business = Business::query()->find(Tenant::idOrFail());
        $tier = $business?->messaging_limit_tier;

        $dailyUsed = (int) CampaignContact::query()->where('sent_at', '>=', now()->startOfDay())->distinct()->count('contact_id');

        $windowStart = now()->subDays(self::CONSECUTIVE_DAYS_WINDOW - 1)->startOfDay();
        $activeDays = CampaignContact::query()->whereNotNull('sent_at')->where('sent_at', '>=', $windowStart)
            ->pluck('sent_at')->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->flip();
        $days = [];
        for ($i = self::CONSECUTIVE_DAYS_WINDOW - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $days[] = ['date' => $date, 'active' => isset($activeDays[$date])];
        }
        $streak = 0;
        for ($i = count($days) - 1; $i >= 0 && $days[$i]['active']; $i--) {
            $streak++;
        }

        return [
            'daily_limit' => ['limit' => $tier ? $this->tierLimit($tier) : 250, 'used' => $dailyUsed, 'tier' => $tier],
            'consecutive_days' => ['count' => $streak, 'window' => self::CONSECUTIVE_DAYS_WINDOW, 'days' => $days],
            'messaging_quality' => ['rating' => $business?->quality_rating],
            // The plan's `campaigns_per_month` (trial defaults while on trial; null = unlimited).
            'monthly_plan' => [
                'limit' => app(EntitlementService::class)->limitFor($business?->id ?? Tenant::idOrFail(), 'campaigns_per_month'),
                'used' => Campaign::query()->where('published_at', '>=', now()->subDays(29)->startOfDay())->count(),
            ],
        ];
    }

    /** Status counters over the campaigns the list shows (a message ledger: one row = one message). */
    public function overviewStats(array $filters): array
    {
        $campaigns = $this->filteredQuery($filters)->get(['id', 'status', 'drip_id']);
        $pick = fn (callable $p) => $campaigns->filter($p)->pluck('id')->all();
        $sending = fn ($c) => $c->status === Campaign::STATUS_SENDING;
        $broadcast = $pick(fn ($c) => ! $c->drip_id);
        $drip = $pick(fn ($c) => (bool) $c->drip_id);
        $bSending = $pick(fn ($c) => ! $c->drip_id && $sending($c));
        $bWaiting = $pick(fn ($c) => ! $c->drip_id && ! $sending($c));
        $dSending = $pick(fn ($c) => $c->drip_id && $sending($c));
        $dWaiting = $pick(fn ($c) => $c->drip_id && ! $sending($c));

        $count = function (array $statuses, array $bIds, array $dIds) {
            $n = $bIds ? CampaignContact::query()->whereIn('campaign_id', $bIds)->whereIn('status', $statuses)->count() : 0;
            if ($dIds) {
                $n += DripRecipientMessage::query()->whereIn('status', $statuses)
                    ->whereIn('drip_recipient_id', DripRecipient::query()->select('id')->whereIn('campaign_id', $dIds))->count();
            }

            return $n;
        };

        $metrics = $this->stats->metrics($campaigns);

        return ['counters' => [
            'sent' => $count(CampaignContact::SENT_STATUSES, $broadcast, $drip),
            'delivered' => $count(['delivered', 'read'], $broadcast, $drip),
            'read' => $count(['read'], $broadcast, $drip),
            'replied' => array_sum(array_column($metrics, 'replied_count')),
            'sending' => $count(CampaignContact::AWAITING_STATUSES, $bSending, $dSending),
            'failed' => $count(['failed'], $broadcast, $drip),
            'processing' => $count(['pending'], $bWaiting, $dWaiting),
            'queued' => $count(['queued'], $bWaiting, $dWaiting),
        ]];
    }

    /** CSV of the All Campaigns table (same filters + sort as the list, no pagination). */
    public function exportCsv(array $filters): string
    {
        [$sort, $order] = $this->parseSort($filters);
        $campaigns = $this->filteredQuery($filters)->orderBy($sort, $order)->get();
        $metrics = $this->stats->metrics($campaigns);
        $rate = fn (int $n, int $d) => $n.' ('.($d > 0 ? (int) round($n / $d * 100) : 0).'%)';

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Campaign Name', 'Sent At', 'Total Recipients', 'Successful', 'Read', 'Replied', 'Delivery Status']);
        foreach ($campaigns as $c) {
            $m = $metrics[$c->id] ?? [];
            $total = (int) $c->total_recipients;
            $when = $c->published_at ?? $c->scheduled_at ?? $c->created_at;
            fputcsv($out, [
                $c->name ?? 'Untitled campaign',
                $when ? $when->format('M d, Y, h:i A') : '—',
                $total,
                $rate((int) ($m['sent_count'] ?? $c->sent_count), $total),
                $rate((int) ($m['read_count'] ?? 0), $total),
                $rate((int) ($m['replied_count'] ?? 0), $total),
                self::STATUS_LABELS[$c->status] ?? $c->status,
            ]);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    // ── serialization ─────────────────────────────────────────────────────────

    /** List/detail shape: stored columns overlaid with computed metrics + website clicks. */
    public function transform(Campaign $c, ?array $metrics = null, ?int $clicks = null): array
    {
        $metrics ??= $this->stats->metrics([$c])[$c->id] ?? [];
        $clicks ??= $this->stats->websiteClicks(collect([$c]))[$c->id] ?? 0;
        $row = $c->attributesToArray();
        foreach (['delivered_count', 'read_count', 'replied_count', 'sent_count', 'failed_count', 'skipped_count'] as $k) {
            if (array_key_exists($k, $metrics)) {
                $row[$k] = $metrics[$k];
            }
        }
        $row['replied_count'] ??= 0;
        $row['website_clicks'] = $clicks;
        $row['message_template'] = $c->relationLoaded('messageTemplate') && $c->messageTemplate
            ? $c->messageTemplate->only(['id', 'name', 'language', 'status', 'category', 'components', 'parameter_format', 'meta_template_id'])
            : null;
        $row['segment'] = $c->relationLoaded('segment') && $c->segment ? $c->segment->only(['id', 'name']) : null;
        $row['drip'] = null;
        if ($c->relationLoaded('drip') && $c->drip) {
            $row['drip'] = $c->drip->relationLoaded('messages') ? $c->drip->toArray() : $c->drip->only(['id', 'name']);
        }

        return $row;
    }

    /** @param iterable<Campaign> $campaigns */
    public function transformMany(iterable $campaigns): array
    {
        $campaigns = collect($campaigns);
        $metrics = $this->stats->metrics($campaigns);
        $clicks = $this->stats->websiteClicks($campaigns);

        return $campaigns->map(fn ($c) => $this->transform($c, $metrics[$c->id] ?? [], $clicks[$c->id] ?? 0))->values()->all();
    }

    public function detail(Campaign $c): array
    {
        $row = $this->transform($c);
        if ($c->audience_type === 'contact_list') {
            $row['contact_ids'] = CampaignContact::query()->where('campaign_id', $c->id)->pluck('contact_id')->all();
        }
        if ($c->isDrip() && $c->drip_id) {
            $row['drip_progress'] = app(DripCampaignService::class)->progress($c);
        }

        return $row;
    }

    /** Sent vs Not-sent recipients (paginated within the requested group) for the insights page. */
    public function recipients(Campaign $c, array $query, bool $mask = false): array
    {
        if ($c->isDrip() && $c->drip_id) {
            return app(DripCampaignService::class)->recipients($c, $query, $mask);
        }

        $statusCounts = CampaignContact::query()->where('campaign_id', $c->id)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $sent = 0;
        $notSent = 0;
        foreach ($statusCounts as $status => $n) {
            if (in_array($status, CampaignContact::SENT_STATUSES, true)) {
                $sent += (int) $n;
            } else {
                $notSent += (int) $n;
            }
        }

        $group = ($query['group'] ?? null) === 'not_sent' ? 'not_sent' : 'sent';
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));

        $q = CampaignContact::query()->where('campaign_id', $c->id)
            ->whereIn('status', $group === 'not_sent' ? CampaignContact::NOT_SENT_STATUSES : CampaignContact::SENT_STATUSES)
            ->with('contact:id,name,country_code,phone,wa_id');
        if (($search = trim((string) ($query['search'] ?? ''))) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $q->whereHas('contact', fn ($cq) => $cq->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('wa_id', 'like', $like)->orWhere('phone', 'like', $like)));
        }
        $p = $q->orderByDesc('updated_at')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);

        return [
            'counts' => ['sent' => $sent, 'not_sent' => $notSent, 'total' => $sent + $notSent],
            'group' => $group,
            'page' => $p->currentPage(),
            'per_page' => $p->perPage(),
            'total' => $p->total(),
            'total_pages' => max(1, $p->lastPage()),
            'is_drip' => false,
            'total_steps' => 1,
            'recipients' => collect($p->items())->map(fn (CampaignContact $r) => [
                'contact_id' => $r->contact_id,
                'name' => $r->contact?->name,
                'country_code' => $r->contact?->country_code,
                'contact_no' => self::displayNumber($r->contact?->phone, $mask),
                'wa_id' => self::displayNumber($r->contact?->wa_id, $mask),
                'status' => $r->status,
                'message_id' => $r->message_id,
                'sent_at' => $r->sent_at,
                'delivered_at' => $r->delivered_at,
                'read_at' => $r->read_at,
                'failed_at' => $r->failed_at,
                'skip_reason' => $r->skip_reason,
                'error_code' => $r->error_code,
                'error_message' => $r->error_message,
            ])->all(),
        ];
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /** Approved, or pending with a Meta id (Meta may have activated it before our sync caught up). */
    public static function isTemplateEligible(MessageTemplate $t): bool
    {
        return $t->status === 'APPROVED' || ($t->status === 'PENDING' && $t->meta_template_id);
    }

    /** Phone masking: admins always see raw numbers; others when the business enabled masking. */
    public static function shouldMask(?Business $business, array $roles): bool
    {
        if (array_intersect($roles, ['owner', 'administrator'])) {
            return false;
        }

        return (bool) ($business?->phone_masking_enabled);
    }

    public static function displayNumber(?string $number, bool $mask): ?string
    {
        if ($number === null || ! $mask) {
            return $number;
        }
        $digits = preg_replace('/\D/', '', $number);
        if (strlen($digits) < 8) {
            return $number;
        }

        return (str_starts_with(trim($number), '+') ? '+' : '').substr($digits, 0, 3).str_repeat('*', strlen($digits) - 7).substr($digits, -4);
    }

    public function parseDate(mixed $value, ?string $timezone = null): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $tz = null;
            if ($timezone) {
                try {
                    $tz = new \DateTimeZone($timezone);
                } catch (\Throwable) {
                    $tz = null;
                }
            }

            return CarbonImmutable::parse($value, $tz)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Plan cap on campaigns published per rolling 30 days (`campaigns_per_month`). Throws the
     * 403 PLAN_LIMIT_REACHED / 402 SUBSCRIPTION_REQUIRED envelope via PlanLimitException.
     */
    private function assertCampaignQuota(Campaign $c): void
    {
        app(EntitlementService::class)->enforceLimit($c->business_id, 'campaigns_per_month', 1,
            "You've reached your plan's campaign limit ({limit} per 30 days). Upgrade to send more.");
    }

    /** A message written for this campaign, not a template or a drip. */
    private function isWritten(Campaign $c): bool
    {
        return ! $c->isDrip() && $c->reach_method === Campaign::REACH_SESSION_MESSAGE;
    }

    private function assertTemplateApproved(Campaign $c): void
    {
        if ($this->isWritten($c) && trim((string) $c->message_body) === '') {
            throw new CampaignException('Write a message for this campaign first.');
        }
        if ($c->isDrip() || $c->reach_method !== Campaign::REACH_TEMPLATE) {
            return;
        }
        $template = $c->messageTemplate()->first();
        if (! $template || ! self::isTemplateEligible($template)) {
            throw new CampaignException('Campaign template is not approved.');
        }
    }

    private function assertChannelConnected(Campaign $c): void
    {
        $business = Business::query()->find($c->business_id);
        if (! $business || ! $business->isChannelConnected()) {
            throw new CampaignException('WhatsApp is not connected for this business.');
        }
    }

    /** Replace the recipient rows with fresh pending ones for the given (tenant-owned) contacts, in order. */
    private function replaceContactList(Campaign $campaign, array $contactIds): void
    {
        CampaignContact::query()->where('campaign_id', $campaign->id)->delete();
        $ids = array_values(array_unique(array_filter($contactIds, 'is_string')));
        if (! $ids) {
            return;
        }
        $valid = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (Contact::query()->whereIn('id', $chunk)->pluck('id') as $id) {
                $valid[$id] = true;
            }
        }
        $stamp = now()->format('Y-m-d H:i:s');
        $rows = [];
        foreach ($ids as $contactId) {
            if (! isset($valid[$contactId])) {
                continue;
            }
            $rows[] = [
                'id' => (string) Str::uuid(),
                'business_id' => $campaign->business_id,
                'campaign_id' => $campaign->id,
                'contact_id' => $contactId,
                'status' => CampaignContact::STATUS_PENDING,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            CampaignContact::query()->insert($chunk);
        }
    }

    private function zeroCounters(): array
    {
        return ['sent_count' => 0, 'delivered_count' => 0, 'read_count' => 0, 'failed_count' => 0, 'skipped_count' => 0];
    }

    private function nullifyEmptyIds(array $data): array
    {
        foreach (['segment_id', 'drip_id', 'message_template_id'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] === '') {
                $data[$k] = null;
            }
        }

        // Browsers may report an old name, such as Asia/Calcutta.
        if (! empty($data['timezone'])) {
            $data['timezone'] = Timezones::normalize($data['timezone']);
        }

        // UI aliases: "later" without a date is a plain draft; with a date it is a scheduled draft.
        // The campaign only leaves draft through POST /{id}/schedule or /{id}/send-now.
        if (array_key_exists('schedule_type', $data)) {
            $data['schedule_type'] = match ($data['schedule_type']) {
                'now' => 'send_now',
                'later' => ! empty($data['scheduled_at']) ? 'scheduled' : null,
                default => $data['schedule_type'],
            };
        }

        return $data;
    }

    private function normalizeName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = trim(preg_replace('/\s+/', ' ', $name));

        return $name === '' ? null : $name;
    }

    private function parseSort(array $filters): array
    {
        [$field, $order] = array_pad(explode(':', (string) ($filters['sort'] ?? '')), 2, null);
        $order = strtolower((string) ($filters['order'] ?? $order ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        return [in_array($field, self::SORTABLE, true) ? $field : 'updated_at', $order];
    }

    /** Daily unique-contact limit for a Meta tier ("250", "1000", "TIER_1K", "TIER_UNLIMITED"…); null = unlimited. */
    private function tierLimit(string $tier): ?int
    {
        $t = strtoupper($tier);
        if (str_contains($t, 'UNLIMITED')) {
            return null;
        }
        if (preg_match('/(\d+)\s*K\b/', $t, $m)) {
            return (int) $m[1] * 1000;
        }
        if (preg_match('/(\d+)/', $t, $m)) {
            return (int) $m[1];
        }

        return 250;
    }
}
