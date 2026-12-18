<?php

namespace App\Services\Campaigns;

use App\Jobs\Campaigns\DispatchCampaign;
use App\Jobs\Campaigns\SendCampaignChunk;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Support\ContactText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Broadcast send path (port of rabbitmq/consumer campaign handlers): a dispatch job claims the
 * pending recipients and fans them out as chunk jobs of 70, chunk N delayed N seconds, which keeps
 * a campaign under Meta's 80 msg/s ceiling. Each recipient goes through the inbox's
 * OutboundMessageService (sender_type `campaign`). All methods run in the current tenant.
 */
class CampaignDispatcher
{
    public const DEFAULT_CHUNK_SIZE = 70;

    public function __construct(
        private CampaignStatsService $stats,
        private TemplateComponentBuilder $builder,
    ) {}

    public static function chunkSize(): int
    {
        return max(1, (int) (config('services.campaigns.chunk_size') ?: self::DEFAULT_CHUNK_SIZE));
    }

    /** Recipients per one-second chunk: the slowest of the campaign's channels sets the pace. */
    public static function chunkSizeFor(Campaign $campaign): int
    {
        if (! $campaign->isMultiChannel()) {
            return self::chunkSize();
        }
        $size = self::chunkSize();
        foreach ($campaign->cascade() as $key) {
            if ($key === Campaign::CHANNEL_WHATSAPP) {
                $size = min($size, CampaignChannels::rate($key));
            } elseif ($c = ChannelConnection::query()->find($key)) {
                $size = min($size, CampaignChannels::rateFor($c)); // per connection: an Exotel SMS number is slower
            }
        }

        return max(1, $size);
    }

    /** Resolve the audience, claim recipients (queued) and queue one delayed job per chunk. */
    public function prepareDispatch(string $campaignId): void
    {
        $campaign = Campaign::query()->find($campaignId);
        if (! $campaign) {
            return;
        }
        if ($campaign->isDrip()) {
            app(DripCampaignService::class)->processEnroll($campaign->id);

            return;
        }
        if (! in_array($campaign->status, [Campaign::STATUS_SCHEDULED, Campaign::STATUS_SENDING], true)) {
            return;
        }

        if (! app(CampaignChannels::class)->canSend($campaign)) {
            $this->failCampaign($campaign, $campaign->isMultiChannel() ? 'none of the campaign channels can send' : 'no connected WhatsApp account, or WhatsApp is switched off');

            return;
        }

        if ($campaign->status === Campaign::STATUS_SCHEDULED) {
            $campaign->update(['status' => Campaign::STATUS_SENDING, 'started_at' => now()]);
        }

        $pending = fn () => CampaignContact::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', CampaignContact::AWAITING_STATUSES);

        $ids = $pending()->orderBy('created_at')->orderBy('id')->pluck('id')->all();
        if (! $ids && $campaign->total_recipients > 0 && ! CampaignContact::query()->where('campaign_id', $campaign->id)->exists()) {
            app(CampaignService::class)->syncRecipientsFromAudience($campaign);
            $ids = $pending()->orderBy('created_at')->orderBy('id')->pluck('id')->all();
        }
        if (! $ids) {
            $this->finalizeIfComplete($campaign->id) || $this->failCampaign($campaign, 'no pending recipients');

            return;
        }

        // Claim before queueing so a redelivered dispatch job cannot queue anyone twice.
        $pending()->update(['status' => CampaignContact::STATUS_QUEUED]);

        $chunks = array_chunk($ids, self::chunkSizeFor($campaign));
        foreach ($chunks as $index => $chunk) {
            $job = new SendCampaignChunk($campaign->business_id, $campaign->id, $chunk, $index, count($chunks));
            dispatch($index > 0 ? $job->delay(now()->addSeconds($index)) : $job);
        }

        Log::info('Campaign chunk jobs queued', ['campaign_id' => $campaign->id, 'chunks' => count($chunks), 'recipients' => count($ids)]);
    }

    /** Send one chunk (≤ 70 recipients still claimed by this dispatch). */
    public function sendChunk(string $campaignId, array $recipientIds): void
    {
        $campaign = Campaign::query()->with('messageTemplate')->find($campaignId);
        if (! $campaign || $campaign->status !== Campaign::STATUS_SENDING) {
            return;
        }

        $recipients = CampaignContact::query()->whereIn('id', $recipientIds)
            ->where('status', CampaignContact::STATUS_QUEUED)->with('contact')->get();

        if ($recipients->isNotEmpty()) {
            $template = $campaign->reach_method === Campaign::REACH_TEMPLATE ? $campaign->messageTemplate : null;
            $sender = $campaign->user_id ? User::query()->find($campaign->user_id) : null;
            foreach ($recipients as $recipient) {
                $this->sendRecipient($recipient, $campaign, $template, $sender);
            }
            $this->stats->refreshStats($campaign->id);
        }

        $this->finalizeIfComplete($campaign->id);
    }

    /** Send to one recipient and record the outcome on its row: 'sent' | 'failed' | 'skipped'. */
    public function sendRecipient(CampaignContact $recipient, Campaign $campaign, ?MessageTemplate $template, ?User $sender): string
    {
        if ($campaign->isMultiChannel()) {
            return app(CampaignCascade::class)->send($recipient, $campaign, $template, $sender);
        }
        $contact = $recipient->contact;
        $skip = match (true) {
            ! $contact || AudienceResolver::normalizeNumber($contact->wa_id) === null => 'invalid_phone',
            (bool) $contact->is_blocked => 'blocked',
            ! $contact->allow_campaign => 'opted_out',
            $campaign->reach_method !== Campaign::REACH_TEMPLATE && ! $this->windowOpen($contact) => 'window_closed',
            default => null,
        };
        if ($skip) {
            $recipient->update(['status' => CampaignContact::STATUS_SKIPPED, 'skip_reason' => $skip]);

            return 'skipped';
        }

        try {
            $conversation = app(ConversationService::class)->findOrCreateForContact($contact);
            $outbound = app(OutboundMessageService::class);

            if ($campaign->reach_method === Campaign::REACH_TEMPLATE) {
                if (! $template) {
                    $recipient->update(['status' => CampaignContact::STATUS_FAILED, 'failed_at' => now(), 'error_message' => 'Template missing on campaign.']);

                    return 'failed';
                }
                $tpl = $template;
                if ($campaign->template_language && $campaign->template_language !== $template->language) {
                    $tpl = clone $template;
                    $tpl->language = $campaign->template_language;
                }
                $components = $this->builder->build($tpl, $campaign->template_variables, $contact, $recipient->id);
                $message = $outbound->sendTemplate($conversation, $tpl, $components, $sender, 'campaign');
            } else {
                $body = trim(ContactText::fill(ContactText::vary((string) $campaign->message_body, $recipient->id), $contact));
                if ($body === '') {
                    $recipient->update(['status' => CampaignContact::STATUS_FAILED, 'failed_at' => now(), 'error_message' => 'Message body is empty.']);

                    return 'failed';
                }
                $message = $outbound->sendText($conversation, $body, $sender, 'campaign');
            }
        } catch (\Throwable $e) {
            Log::warning('Campaign recipient send failed', ['campaign_id' => $campaign->id, 'recipient_id' => $recipient->id, 'error' => $e->getMessage()]);
            $recipient->update([
                'status' => CampaignContact::STATUS_FAILED, 'failed_at' => now(),
                'error_code' => 'SEND_ERROR', 'error_message' => $e->getMessage(),
            ]);

            return 'failed';
        }

        if ($message->status === 'failed') {
            $recipient->update([
                'status' => CampaignContact::STATUS_FAILED,
                'message_id' => $message->id,
                'meta_message_id' => $message->wamid,
                'failed_at' => now(),
                'error_code' => $message->error_code ?: 'SEND_FAILED',
                'error_message' => $message->error_message ?: 'WhatsApp rejected the message.',
            ]);

            return 'failed';
        }

        $status = in_array($message->status, ['delivered', 'read'], true) ? $message->status : CampaignContact::STATUS_SENT;
        $recipient->update([
            'status' => $status,
            'message_id' => $message->id,
            'meta_message_id' => $message->wamid,
            'sent_at' => $message->sent_at ?? now(),
            'delivered_at' => $message->delivered_at,
            'read_at' => $message->read_at,
            'error_code' => null,
            'error_message' => null,
            'skip_reason' => null,
            'failed_at' => null,
        ]);

        return 'sent';
    }

    /** WhatsApp takes a message that is not a template only within 24 hours of the customer's last one. */
    private function windowOpen(Contact $contact): bool
    {
        return Conversation::withTrashed()->where('contact_id', $contact->id)->where('channel', Conversation::WHATSAPP)
            ->where('window_expires_at', '>', now())->exists();
    }

    /**
     * Close the campaign once nobody is left to send to: `sent`, or `failed` when nothing got through.
     * Conditional on status = sending so concurrent chunks close it exactly once. Returns true if closed.
     */
    public function finalizeIfComplete(string $campaignId): bool
    {
        $base = fn () => CampaignContact::query()->where('campaign_id', $campaignId);
        if ($base()->whereIn('status', CampaignContact::AWAITING_STATUSES)->exists()) {
            return false;
        }
        $reached = $base()->whereIn('status', CampaignContact::SENT_STATUSES)->count();
        $rejected = $base()->where('status', CampaignContact::STATUS_FAILED)->count();
        $total = $base()->count();
        if ($total === 0) {
            return false;
        }

        $closed = Campaign::query()->whereKey($campaignId)->where('status', Campaign::STATUS_SENDING)->update([
            'status' => ($reached === 0 && $rejected > 0) ? Campaign::STATUS_FAILED : Campaign::STATUS_SENT,
            'completed_at' => now(),
        ]);
        if ($closed) {
            $this->stats->refreshStats($campaignId);
            Log::info('Campaign completed', ['campaign_id' => $campaignId, 'sent' => $reached, 'failed' => $rejected]);
        }

        return (bool) $closed;
    }

    public function failCampaign(Campaign $campaign, string $reason): bool
    {
        Log::warning('Campaign dispatch failed', ['campaign_id' => $campaign->id, 'reason' => $reason]);
        $campaign->update(['status' => Campaign::STATUS_FAILED, 'completed_at' => now()]);

        return true;
    }

    /** Requeue every failed recipient of a campaign. */
    public function resendFailed(Campaign $campaign): array
    {
        $this->assertCanSend($campaign);
        if ($campaign->isDrip()) {
            return app(DripCampaignService::class)->resendFailed($campaign);
        }

        $failed = CampaignContact::query()->where('campaign_id', $campaign->id)->where('status', CampaignContact::STATUS_FAILED);
        $requeued = (clone $failed)->count();
        if (! $requeued) {
            throw new CampaignException('There are no failed recipients to resend.');
        }

        DB::transaction(function () use ($failed, $campaign) {
            $failed->update(['status' => CampaignContact::STATUS_PENDING, 'error_code' => null, 'error_message' => null, 'failed_at' => null]);
            $campaign->update(['status' => Campaign::STATUS_SENDING, 'completed_at' => null]);
        });
        $this->stats->refreshStats($campaign->id);
        DispatchCampaign::dispatch($campaign->business_id, $campaign->id);

        return ['requeued' => $requeued];
    }

    /** Retry one failed recipient synchronously and report its new state. */
    public function resendRecipient(Campaign $campaign, string $contactId): array
    {
        if ($campaign->isDrip()) {
            return app(DripCampaignService::class)->resendRecipient($campaign, $contactId);
        }

        $recipient = CampaignContact::query()->where('campaign_id', $campaign->id)->where('contact_id', $contactId)->with('contact')->first();
        if (! $recipient) {
            throw new CampaignException('Recipient not found in this campaign.', 404);
        }
        if ($recipient->status !== CampaignContact::STATUS_FAILED) {
            throw new CampaignException('Only a failed recipient can be resent.');
        }
        $this->assertCanSend($campaign);

        $template = $campaign->reach_method === Campaign::REACH_TEMPLATE ? $campaign->messageTemplate : null;
        $sender = $campaign->user_id ? User::query()->find($campaign->user_id) : null;
        $outcome = $this->sendRecipient($recipient, $campaign, $template, $sender);
        $this->stats->refreshStats($campaign->id);
        $recipient->refresh();

        return [
            'outcome' => $outcome,
            'recipient' => [
                'contact_id' => $recipient->contact_id,
                'status' => $recipient->status,
                'sent_at' => $recipient->sent_at,
                'failed_at' => $recipient->failed_at,
                'skip_reason' => $recipient->skip_reason,
                'error_code' => $recipient->error_code,
                'error_message' => $recipient->error_message,
            ],
        ];
    }

    private function assertCanSend(Campaign $campaign): void
    {
        if (! app(CampaignChannels::class)->canSend($campaign)) {
            throw new CampaignException($campaign->isMultiChannel()
                ? 'None of this campaign\'s channels can send right now. Connect or switch one on in Settings, Channels.'
                : 'No connected WhatsApp number is available to send from (it may be switched off in Settings, Channels).');
        }
    }
}
