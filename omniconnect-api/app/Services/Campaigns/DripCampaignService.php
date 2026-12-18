<?php

namespace App\Services\Campaigns;

use App\Jobs\Campaigns\SendDripStep;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Conversation;
use App\Models\Drip;
use App\Models\DripMessage;
use App\Models\DripRecipient;
use App\Models\DripRecipientMessage;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Drip campaigns (port of drip-campaign.service + drip-reconcile-scheduler): enroll the audience,
 * then each recipient walks the enabled steps one at a time — every step is a delayed queued job
 * scheduled when the previous one has actually been sent. Current tenant unless noted.
 */
class DripCampaignService
{
    public const RECONCILE_GRACE_MINUTES = 5;

    public const RECONCILE_BATCH = 200;

    public function __construct(
        private DripService $drips,
        private CampaignStatsService $stats,
        private TemplateComponentBuilder $builder,
    ) {}

    // ── start ─────────────────────────────────────────────────────────────────

    public function sendNow(Campaign $c): void
    {
        $this->assertReady($c);
        DB::transaction(function () use ($c) {
            $contacts = $this->audienceContactIds($c);
            $total = $this->enroll($c, $contacts);
            $now = now();
            $c->update([
                'schedule_type' => 'send_now', 'scheduled_at' => null, 'status' => Campaign::STATUS_SENDING,
                'published_at' => $now, 'started_at' => $now, 'completed_at' => null, 'total_recipients' => $total,
                'sent_count' => 0, 'delivered_count' => 0, 'read_count' => 0, 'failed_count' => 0, 'skipped_count' => 0,
            ]);
        });
    }

    public function schedule(Campaign $c, CarbonInterface $at, ?string $timezone): void
    {
        $this->assertReady($c);
        DB::transaction(function () use ($c, $at, $timezone) {
            $contacts = $this->audienceContactIds($c);
            $c->update([
                'schedule_type' => 'scheduled', 'scheduled_at' => $at, 'timezone' => $timezone ?: $c->timezone,
                'status' => Campaign::STATUS_SCHEDULED, 'published_at' => now(), 'total_recipients' => count($contacts),
                'sent_count' => 0, 'delivered_count' => 0, 'read_count' => 0, 'failed_count' => 0, 'skipped_count' => 0,
            ]);
        });
    }

    /** Enroll job: make sure every audience contact has a journey and queue each journey's first step. */
    public function processEnroll(string $campaignId): void
    {
        $campaign = Campaign::query()->find($campaignId);
        if (! $campaign || ! $campaign->isDrip() || ! in_array($campaign->status, [Campaign::STATUS_SCHEDULED, Campaign::STATUS_SENDING], true)) {
            return;
        }

        try {
            $steps = $this->assertReady($campaign);
            $contacts = $this->audienceContactIds($campaign);
            $this->enroll($campaign, $contacts);
            $campaign->update(array_filter([
                'total_recipients' => count($contacts),
                'status' => Campaign::STATUS_SENDING,
                'started_at' => $campaign->started_at ?? now(),
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            Log::warning('Drip campaign could not start; marking it failed.', ['campaign_id' => $campaignId, 'error' => $e->getMessage()]);
            $campaign->update(['status' => Campaign::STATUS_FAILED, 'completed_at' => now()]);

            return;
        }

        $first = $steps->first();
        $tz = $this->timezone($campaign);
        $recipients = DripRecipient::query()->where('campaign_id', $campaignId)->where('status', DripRecipient::STATUS_ACTIVE)->get();
        if ($recipients->isEmpty()) {
            $campaign->update(['status' => Campaign::STATUS_FAILED, 'completed_at' => now()]);

            return;
        }
        foreach ($recipients as $recipient) {
            $sent = DripRecipientMessage::query()->where('drip_recipient_id', $recipient->id)
                ->where('drip_message_id', $first->id)->value('status');
            if ($sent === 'sent') {
                continue;
            }
            $this->scheduleStep($recipient, $first, $recipient->started_at ?? now(), $tz);
        }
    }

    /** Compute the step's send time, upsert its delivery row and queue the (delayed) send job. */
    public function scheduleStep(DripRecipient $recipient, DripMessage $step, CarbonInterface $anchor, ?string $tz): void
    {
        $sendAt = DripSchedule::computeNextSendAt($anchor, $step, $tz);
        $this->queueStep($recipient, $step, $sendAt);
    }

    private function queueStep(DripRecipient $recipient, DripMessage $step, CarbonInterface $sendAt): void
    {
        $delivery = DripRecipientMessage::query()->firstOrCreate(
            ['drip_recipient_id' => $recipient->id, 'drip_message_id' => $step->id],
            ['status' => 'pending', 'scheduled_at' => $sendAt]
        );
        if ($delivery->status === 'sent') {
            return; // each step is delivered exactly once
        }
        $delivery->update(['status' => 'pending', 'scheduled_at' => $sendAt]);
        $recipient->update(['current_step_order' => $step->sort_order, 'next_send_at' => $sendAt]);

        $job = new SendDripStep($recipient->business_id, $recipient->campaign_id, $recipient->id, $step->id);
        $delay = DripSchedule::delaySecondsUntil($sendAt);
        dispatch($delay > 0 ? $job->delay($delay) : $job);
    }

    // ── step send ─────────────────────────────────────────────────────────────

    public function processStepSend(string $campaignId, string $recipientId, string $stepId): void
    {
        $campaign = Campaign::query()->find($campaignId);
        if (! $campaign || ! $campaign->isDrip()) {
            return;
        }
        $recipient = DripRecipient::query()->where('campaign_id', $campaignId)->where('status', DripRecipient::STATUS_ACTIVE)
            ->with('contact')->find($recipientId);
        if (! $recipient) {
            return;
        }
        $delivery = DripRecipientMessage::query()->where('drip_recipient_id', $recipientId)->where('drip_message_id', $stepId)
            ->with('dripMessage.messageTemplate')->first();
        if (! $delivery || $delivery->status !== 'pending') {
            return;
        }
        if ($delivery->scheduled_at && $delivery->scheduled_at->gt(now()->addSeconds(5))) {
            return; // superseded by a later reschedule
        }

        $tz = $this->timezone($campaign);
        $step = $delivery->dripMessage;
        $template = $step?->messageTemplate;
        if (! $step || ! $template) {
            $delivery->update(['status' => 'failed', 'failed_at' => now(), 'error_message' => 'Drip step or template missing.']);
            $this->endJourney($recipient, DripRecipient::STATUS_FAILED);
            $this->finalize($campaignId);

            return;
        }

        if (! DripSchedule::isWithinStepSchedule(now(), $step, $tz)) {
            $this->queueStep($recipient, $step, DripSchedule::alignToStepSchedule(now()->addMinute(), $step, $tz));

            return;
        }

        $contact = $recipient->contact;
        if ($campaign->isMultiChannel()) {
            $this->sendStepOnChannels($campaign, $recipient, $delivery, $step, $template, $tz);

            return;
        }
        if (! $contact || AudienceResolver::normalizeNumber($contact->wa_id) === null || $contact->is_blocked) {
            $delivery->update(['status' => 'skipped', 'skip_reason' => $contact && $contact->is_blocked ? 'blocked' : 'invalid_phone']);
            $this->endJourney($recipient, DripRecipient::STATUS_STOPPED);
            $this->finalize($campaignId);

            return;
        }

        $business = Business::query()->find($campaign->business_id);
        if (! $business || ! $business->isChannelConnected()) {
            $delivery->update(['status' => 'failed', 'failed_at' => now(), 'error_message' => 'WhatsApp account not connected.']);
            $this->endJourney($recipient, DripRecipient::STATUS_FAILED);
            $this->finalize($campaignId);

            return;
        }

        try {
            $tpl = $template;
            if ($step->template_language && $step->template_language !== $template->language) {
                $tpl = clone $template;
                $tpl->language = $step->template_language;
            }
            $components = $this->builder->build($tpl, $step->template_variables, $contact);
            $conversation = app(ConversationService::class)->findOrCreateForContact($contact);
            $sender = $campaign->user_id ? User::query()->find($campaign->user_id) : null;
            $message = app(OutboundMessageService::class)->sendTemplate($conversation, $tpl, $components, $sender, 'campaign');
        } catch (\Throwable $e) {
            $delivery->update(['status' => 'failed', 'failed_at' => now(), 'error_code' => 'SEND_ERROR', 'error_message' => $e->getMessage()]);
            $this->endJourney($recipient, DripRecipient::STATUS_FAILED);
            $this->finalize($campaignId);

            return;
        }

        if ($message->status === 'failed') {
            $delivery->update([
                'status' => 'failed', 'message_id' => $message->id, 'meta_message_id' => $message->wamid, 'failed_at' => now(),
                'error_code' => $message->error_code ?: 'SEND_FAILED', 'error_message' => $message->error_message ?: 'WhatsApp rejected the message.',
            ]);
            $this->endJourney($recipient, DripRecipient::STATUS_FAILED);
            $this->finalize($campaignId);

            return;
        }

        $this->stepSent($campaign, $recipient, $delivery, $step, $message, $tz);
    }

    /**
     * A drip on several channels: the step goes out on the campaign's first channel that takes it (CampaignCascade, the
     * path one-off campaigns use). WhatsApp sends the step's template; the other channels its text.
     */
    private function sendStepOnChannels(Campaign $campaign, DripRecipient $recipient, DripRecipientMessage $delivery, DripMessage $step, MessageTemplate $template, string $tz): void
    {
        $contact = $recipient->contact;
        if (! $contact) {
            $delivery->update(['status' => 'skipped', 'skip_reason' => 'invalid_phone']);
            $this->endJourney($recipient, DripRecipient::STATUS_STOPPED);
            $this->finalize($campaign->id);

            return;
        }
        $sender = $campaign->user_id ? User::query()->find($campaign->user_id) : null;
        $r = app(CampaignCascade::class)->sendStep($campaign, $contact, $template, $step->template_variables, $step->template_language, $sender, $recipient->id);
        $message = $r['message'];
        if ($r['outcome'] === 'sent') {
            $this->stepSent($campaign, $recipient, $delivery, $step, $message, $tz, $r['channel_type']);

            return;
        }
        if ($r['outcome'] === 'failed') {
            $delivery->update([
                'status' => 'failed', 'channel_type' => $r['channel_type'], 'message_id' => $message?->id, 'meta_message_id' => $message?->wamid, 'failed_at' => now(),
                'error_code' => mb_substr((string) ($r['error_code'] ?: 'SEND_FAILED'), 0, 50), 'error_message' => $r['error_message'] ?: 'The channel refused the message.',
            ]);
            $this->endJourney($recipient, DripRecipient::STATUS_FAILED);
        } else {
            $delivery->update(['status' => 'skipped', 'channel_type' => $r['channel_type'], 'skip_reason' => $r['reason']]);
            $this->endJourney($recipient, DripRecipient::STATUS_STOPPED);
        }
        $this->finalize($campaign->id);
    }

    /** The step went out: record it and queue the next step (or end the journey). */
    private function stepSent(Campaign $campaign, DripRecipient $recipient, DripRecipientMessage $delivery, DripMessage $step, Message $message, string $tz, ?string $channelType = null): void
    {
        $campaignId = $campaign->id;
        $sentAt = now();
        $delivery->update([
            'status' => in_array($message->status, ['delivered', 'read'], true) ? $message->status : 'sent',
            'message_id' => $message->id, 'meta_message_id' => $message->wamid, 'sent_at' => $sentAt,
            'error_code' => null, 'error_message' => null, 'skip_reason' => null,
        ] + ($channelType ? ['channel_type' => $channelType] : []));

        // A reply may have stopped the journey while this send was in flight.
        $recipient->refresh();
        if ($recipient->status === DripRecipient::STATUS_ACTIVE) {
            $steps = $this->drips->enabledSteps($campaign->drip_id);
            $index = $steps->search(fn ($s) => $s->id === $step->id);
            $next = $index !== false ? $steps->get($index + 1) : null;
            if ($next) {
                $this->scheduleStep($recipient, $next, $sentAt, $tz);
            } else {
                $recipient->update(['status' => DripRecipient::STATUS_COMPLETED, 'completed_at' => $sentAt, 'next_send_at' => null]);
            }
        }

        $this->finalize($campaignId);
    }

    /** Re-tally and close the campaign once every journey has ended. */
    public function finalize(string $campaignId): void
    {
        $campaign = $this->stats->refreshStats($campaignId);
        if (! $campaign) {
            return;
        }
        $active = DripRecipient::query()->where('campaign_id', $campaignId)->where('status', DripRecipient::STATUS_ACTIVE)->count();
        $enrolled = DripRecipient::query()->where('campaign_id', $campaignId)->count();
        if (! $active && $enrolled > 0 && $enrolled >= max((int) $campaign->total_recipients, 1)) {
            Campaign::query()->whereKey($campaignId)->where('status', Campaign::STATUS_SENDING)
                ->update(['status' => Campaign::STATUS_SENT, 'completed_at' => now()]);
        }
    }

    // ── replies / retries ─────────────────────────────────────────────────────

    /** Stop the contact's active journeys whose drip has stop_on_reply (inbound webhook). */
    public function stopOnCustomerReply(string $contactId): int
    {
        $recipients = DripRecipient::query()->where('contact_id', $contactId)->where('status', DripRecipient::STATUS_ACTIVE)
            ->whereHas('drip', fn ($q) => $q->where('stop_on_reply', true))
            ->whereHas('campaign', fn ($q) => $q->where('status', Campaign::STATUS_SENDING))
            ->get(['id', 'campaign_id']);
        if ($recipients->isEmpty()) {
            return 0;
        }
        $ids = $recipients->pluck('id')->all();
        DripRecipientMessage::query()->whereIn('drip_recipient_id', $ids)->where('status', 'pending')
            ->update(['status' => 'skipped', 'skip_reason' => 'customer_reply']);
        DripRecipient::query()->whereIn('id', $ids)->update([
            'status' => DripRecipient::STATUS_STOPPED, 'stop_reason' => 'customer_reply', 'stopped_at' => now(), 'next_send_at' => null,
        ]);
        foreach ($recipients->pluck('campaign_id')->unique() as $campaignId) {
            $this->finalize($campaignId);
        }

        return count($ids);
    }

    public function resendFailed(Campaign $c): array
    {
        $recipients = DripRecipient::query()->where('campaign_id', $c->id)
            ->whereNotIn('id', DripRecipientMessage::query()->select('drip_recipient_id')->whereIn('status', ['pending', 'queued']))
            ->get();
        $requeued = 0;
        foreach ($recipients as $recipient) {
            $delivery = $this->retryableDelivery($recipient->id);
            if (! $delivery) {
                continue;
            }
            $this->requeue($recipient, $delivery);
            SendDripStep::dispatch($c->business_id, $c->id, $recipient->id, $delivery->drip_message_id);
            $requeued++;
        }
        if (! $requeued) {
            throw new CampaignException('There are no failed recipients to resend.');
        }
        Campaign::query()->whereKey($c->id)->update(['status' => Campaign::STATUS_SENDING, 'completed_at' => null]);

        return ['requeued' => $requeued];
    }

    /**
     * Automatic retry (CampaignRetryService): requeue journeys that ended on a due temporary failure.
     * Contacts who opted out, or replied to a stop-on-reply drip since the failure, are left alone.
     *
     * @param  callable(Builder): Builder  $due  limits deliveries to those due for a retry
     */
    public function autoRetry(Campaign $c, callable $due): int
    {
        $recipients = DripRecipient::query()->where('campaign_id', $c->id)->where('status', DripRecipient::STATUS_FAILED)
            ->whereHas('contact', fn ($q) => $q->where('allow_campaign', true));
        $deliveries = $due(DripRecipientMessage::query()->whereIn('drip_recipient_id', (clone $recipients)->select('id')))
            ->with('dripMessage:id,sort_order')->get();
        $recipients = $recipients->get()->keyBy('id');
        $stopOnReply = (bool) $c->drip?->stop_on_reply;

        $jobs = [];
        foreach ($deliveries as $delivery) {
            $recipient = $recipients->get($delivery->drip_recipient_id);
            if (! $recipient || ($stopOnReply && Conversation::query()->where('contact_id', $recipient->contact_id)
                ->where('last_inbound_at', '>=', $delivery->failed_at)->exists())) {
                continue;
            }
            $this->requeue($recipient, $delivery);
            $delivery->increment('retry_count');
            $jobs[] = new SendDripStep($c->business_id, $c->id, $recipient->id, $delivery->drip_message_id);
        }
        if ($jobs) {
            Campaign::query()->whereKey($c->id)->update(['status' => Campaign::STATUS_SENDING, 'completed_at' => null]);
            foreach ($jobs as $job) {
                dispatch($job);
            }
        }

        return count($jobs);
    }

    public function resendRecipient(Campaign $c, string $contactId): array
    {
        $recipient = DripRecipient::query()->where('campaign_id', $c->id)->where('contact_id', $contactId)->first();
        if (! $recipient) {
            throw new CampaignException('Recipient not found in this campaign.', 404);
        }
        $delivery = $this->retryableDelivery($recipient->id);
        if (! $delivery) {
            throw new CampaignException('Only a failed recipient can be resent.');
        }
        Campaign::query()->whereKey($c->id)->whereIn('status', [Campaign::STATUS_SENT, Campaign::STATUS_FAILED])
            ->update(['status' => Campaign::STATUS_SENDING, 'completed_at' => null]);
        $this->requeue($recipient, $delivery);
        $this->processStepSend($c->id, $recipient->id, $delivery->drip_message_id);
        $delivery->refresh();

        return [
            'outcome' => $delivery->status,
            'recipient' => [
                'contact_id' => $contactId,
                'status' => $delivery->status,
                'sent_at' => $delivery->sent_at,
                'failed_at' => $delivery->failed_at,
                'skip_reason' => $delivery->skip_reason,
                'error_code' => $delivery->error_code,
                'error_message' => $delivery->error_message,
            ],
        ];
    }

    /**
     * Close stranded journeys (all tenants): ACTIVE recipients whose send time is well past and that
     * have no pending step left — a send job died between writing its row and advancing. Returns count.
     */
    public static function reconcileStranded(): int
    {
        $stranded = DripRecipient::query()->withoutGlobalScope('business')
            ->where('status', DripRecipient::STATUS_ACTIVE)
            ->where('next_send_at', '<', now()->subMinutes(self::RECONCILE_GRACE_MINUTES))
            ->whereNotIn('id', DripRecipientMessage::query()->withoutGlobalScope('business')->select('drip_recipient_id')->whereIn('status', ['pending', 'queued']))
            ->orderBy('next_send_at')->limit(self::RECONCILE_BATCH)->get();

        $affected = [];
        foreach ($stranded as $recipient) {
            $recipient->update(['status' => DripRecipient::STATUS_FAILED, 'stop_reason' => 'error', 'next_send_at' => null, 'stopped_at' => now()]);
            $affected[$recipient->campaign_id] = $recipient->business_id;
        }
        foreach ($affected as $campaignId => $businessId) {
            Tenant::run($businessId, fn () => app(self::class)->finalize($campaignId));
        }

        return $stranded->count();
    }

    // ── insights ──────────────────────────────────────────────────────────────

    public function progress(Campaign $c): array
    {
        $steps = DripMessage::query()->where('drip_id', $c->drip_id)->where('is_enabled', true)->count();
        $rows = DripRecipientMessage::query()
            ->whereIn('drip_recipient_id', DripRecipient::query()->select('id')->where('campaign_id', $c->id))
            ->get(['drip_recipient_id', 'drip_message_id', 'status']);
        $sentStates = CampaignContact::SENT_STATUSES;
        $awaiting = CampaignContact::AWAITING_STATUSES;

        $pending = 0;
        foreach ($rows->groupBy('drip_recipient_id') as $group) {
            $statuses = $group->pluck('status')->all();
            if (! array_intersect($statuses, $awaiting)) {
                continue;
            }
            $settled = count(array_filter($statuses, fn ($s) => ! in_array($s, $awaiting, true)));
            $pending += max($steps - $settled, 0);
        }

        return [
            'total_steps' => $steps,
            'steps_sent' => $rows->whereIn('status', $sentStates)->count(),
            'steps_failed' => $rows->where('status', 'failed')->count(),
            'steps_pending' => $pending,
            'recipients_active' => DripRecipient::query()->where('campaign_id', $c->id)->where('status', DripRecipient::STATUS_ACTIVE)->count(),
            'steps' => $rows->groupBy('drip_message_id')->map(fn ($g, $id) => [
                'step_id' => $id,
                'sent_count' => $g->whereIn('status', $sentStates)->count(),
                'failed_count' => $g->where('status', 'failed')->count(),
            ])->values()->all(),
        ];
    }

    /** One row per contact rolled up from its steps (best outcome), with the per-step journey. */
    public function recipients(Campaign $c, array $query, bool $mask): array
    {
        $reached = DripRecipientMessage::query()->select('drip_recipient_id')->whereIn('status', CampaignContact::SENT_STATUSES);
        $base = fn () => DripRecipient::query()->where('campaign_id', $c->id);
        $totalSteps = DripMessage::query()->where('drip_id', $c->drip_id)->where('is_enabled', true)->count();
        $sentCount = $base()->whereIn('id', $reached)->count();
        $notSentCount = $base()->whereNotIn('id', $reached)->count();

        $group = ($query['group'] ?? null) === 'not_sent' ? 'not_sent' : 'sent';
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));
        $q = $group === 'sent' ? $base()->whereIn('id', $reached) : $base()->whereNotIn('id', $reached);
        if (($search = trim((string) ($query['search'] ?? ''))) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $q->whereHas('contact', fn ($cq) => $cq->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('wa_id', 'like', $like)->orWhere('phone', 'like', $like)));
        }
        $p = $q->with(['contact:id,name,country_code,phone,wa_id', 'messages.dripMessage:id,sort_order,message_template_id', 'messages.dripMessage.messageTemplate:id,name'])
            ->orderByDesc('updated_at')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);

        return [
            'counts' => ['sent' => $sentCount, 'not_sent' => $notSentCount, 'total' => $sentCount + $notSentCount],
            'group' => $group,
            'page' => $p->currentPage(),
            'per_page' => $p->perPage(),
            'total' => $p->total(),
            'total_pages' => max(1, $p->lastPage()),
            'is_drip' => true,
            'total_steps' => $totalSteps,
            'recipients' => collect($p->items())->map(fn (DripRecipient $r) => $this->formatRecipient($r, $totalSteps, $mask))->all(),
        ];
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function formatRecipient(DripRecipient $r, int $totalSteps, bool $mask): array
    {
        $deliveries = $r->messages->sortBy(fn ($d) => $d->dripMessage?->sort_order ?? 0)->values();
        $statuses = $deliveries->pluck('status')->all();
        $status = 'pending';
        foreach (['read', 'delivered', 'sent', 'failed', 'skipped'] as $s) {
            if (in_array($s, $statuses, true)) {
                $status = $s;
                break;
            }
        }
        $matching = $deliveries->where('status', $status)->values();
        $headline = in_array($status, ['failed', 'skipped'], true) ? $matching->first() : ($matching->last() ?? $deliveries->last());

        return [
            'contact_id' => $r->contact_id,
            'name' => $r->contact?->name,
            'country_code' => $r->contact?->country_code,
            'contact_no' => CampaignService::displayNumber($r->contact?->phone, $mask),
            'wa_id' => CampaignService::displayNumber($r->contact?->wa_id, $mask),
            'status' => $status,
            'sent_at' => $headline?->sent_at,
            'delivered_at' => $headline?->delivered_at,
            'read_at' => $headline?->read_at,
            'failed_at' => $headline?->failed_at,
            'skip_reason' => $headline?->skip_reason,
            'channel_type' => $headline?->channel_type,
            'error_code' => $headline?->error_code,
            'error_message' => $headline?->error_message,
            'journey' => [
                'status' => $r->status,
                'stop_reason' => $r->stop_reason,
                'current_step' => $r->current_step_order,
                'total_steps' => $totalSteps,
                'sent_steps' => $deliveries->whereIn('status', CampaignContact::SENT_STATUSES)->count(),
                'next_send_at' => $r->next_send_at,
                'started_at' => $r->started_at,
                'ended_at' => $r->completed_at ?? $r->stopped_at,
            ],
            'steps' => $deliveries->map(fn ($d) => [
                'step_id' => $d->drip_message_id,
                'sort_order' => $d->dripMessage?->sort_order,
                'template_name' => $d->dripMessage?->messageTemplate?->name,
                'status' => $d->status,
                'channel_type' => $d->channel_type, // null: WhatsApp (a drip on one channel)
                'scheduled_at' => $d->scheduled_at,
                'sent_at' => $d->sent_at,
                'delivered_at' => $d->delivered_at,
                'read_at' => $d->read_at,
                'failed_at' => $d->failed_at,
                'skip_reason' => $d->skip_reason,
                'error_code' => $d->error_code,
                'error_message' => $d->error_message,
            ])->all(),
        ];
    }

    /** @return Collection<int, DripMessage> enabled steps */
    private function assertReady(Campaign $c): Collection
    {
        if (! $c->drip_id) {
            throw new CampaignException('drip_id is required for drip campaigns.');
        }
        $drip = Drip::query()->where('is_active', true)->find($c->drip_id);
        if (! $drip) {
            throw new CampaignException('Drip template not found or inactive.');
        }
        $steps = $this->drips->enabledSteps($drip->id);
        if ($steps->isEmpty()) {
            throw new CampaignException('Drip has no enabled messages.');
        }

        return $steps;
    }

    /** Sync the audience into campaign_contacts (the contact store) and return its ids. */
    private function audienceContactIds(Campaign $c): array
    {
        $count = app(CampaignService::class)->syncRecipientsFromAudience($c);
        if (! $count) {
            throw new CampaignException('No eligible contacts found for this campaign audience.');
        }

        return CampaignContact::query()->where('campaign_id', $c->id)->pluck('contact_id')->unique()->values()->all();
    }

    /** Create journeys for contacts not yet enrolled; restart from scratch when a finished run is re-sent. */
    private function enroll(Campaign $c, array $contactIds): int
    {
        if (! $contactIds) {
            return 0;
        }
        $existing = DripRecipient::query()->where('campaign_id', $c->id)->pluck('contact_id')->flip();
        $active = DripRecipient::query()->where('campaign_id', $c->id)->where('status', DripRecipient::STATUS_ACTIVE)->count();
        if ($active === 0 && $existing->isNotEmpty()) {
            DripRecipient::query()->where('campaign_id', $c->id)->delete();
            $existing = collect();
        }
        $now = now();
        foreach ($contactIds as $contactId) {
            if ($existing->has($contactId)) {
                continue;
            }
            DripRecipient::create([
                'campaign_id' => $c->id, 'contact_id' => $contactId, 'drip_id' => $c->drip_id,
                'status' => DripRecipient::STATUS_ACTIVE, 'current_step_order' => 1, 'started_at' => $now, 'next_send_at' => null,
            ]);
        }

        return DripRecipient::query()->where('campaign_id', $c->id)->count();
    }

    private function endJourney(DripRecipient $r, string $status): void
    {
        $r->update(['status' => $status, 'stop_reason' => 'error', 'next_send_at' => null, 'stopped_at' => now()]);
    }

    private function retryableDelivery(string $recipientId): ?DripRecipientMessage
    {
        return DripRecipientMessage::query()->where('drip_recipient_id', $recipientId)->whereIn('status', ['failed', 'skipped'])
            ->with('dripMessage:id,sort_order')->get()
            ->sortBy(fn ($d) => $d->dripMessage?->sort_order ?? 0)->first();
    }

    private function requeue(DripRecipient $recipient, DripRecipientMessage $delivery): void
    {
        $now = now();
        $delivery->update(['status' => 'pending', 'scheduled_at' => $now, 'error_code' => null, 'error_message' => null, 'skip_reason' => null, 'failed_at' => null]);
        $recipient->update([
            'status' => DripRecipient::STATUS_ACTIVE, 'stop_reason' => null, 'stopped_at' => null, 'completed_at' => null,
            'current_step_order' => $delivery->dripMessage?->sort_order ?? $recipient->current_step_order, 'next_send_at' => $now,
        ]);
    }

    private function timezone(Campaign $c): string
    {
        return trim((string) $c->timezone) ?: DripSchedule::DEFAULT_TIMEZONE;
    }
}
