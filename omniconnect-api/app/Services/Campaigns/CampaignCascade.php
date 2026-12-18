<?php

namespace App\Services\Campaigns;

use App\Jobs\Campaigns\ContinueCampaignFallback;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EmailTemplate;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Email\EmailTemplateRenderer;
use App\Services\Email\EmailUnsubscribe;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Support\ContactText;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Sends one recipient of a campaign on several channels: its channels are tried in order until one takes the message.
 * A channel is passed over when it is not connected or switched off, the contact can't be reached on it (no number, never
 * wrote to it, 24-hour window closed) or it refuses the message for good. A temporary failure (throttling, the service
 * unreachable) stops the cascade instead, so the recipient is retried on the same channel later.
 *
 * After a message leaves and a later channel exists, the row is watched (fallback_due_at): a message the channel later
 * reports failed, or a WhatsApp message not delivered within the campaign's fallback_after_minutes, moves on to the next
 * channel. Every try is kept in the row's attempts. Opted-out and blocked contacts are never sent to on any channel.
 */
class CampaignCascade
{
    /** Meta throttling and service-unavailable codes: try again later on the same channel rather than fall back. */
    public const TRANSIENT_CODES = ['2', '4', '80007', '130429', '131000', '131016', '131056', '131057', '133004'];

    /** How long a sent message is watched for a failure report when there is no delivery wait. */
    public const WATCH_MINUTES = 1440;

    public const MAX_ATTEMPTS_KEPT = 20;

    public function __construct(
        private CampaignChannels $channels,
        private TemplateComponentBuilder $builder,
    ) {}

    /**
     * Tries the campaign's channels from $from on. $continuing: a message already went out (or failed later), so when no
     * other channel takes it the row keeps its state and only the attempts are added.
     *
     * @return string sent | failed | skipped | kept
     */
    public function send(CampaignContact $r, Campaign $c, ?MessageTemplate $template, ?User $sender, int $from = 0, bool $continuing = false): string
    {
        $contact = $r->contact;
        $attempts = (array) ($r->attempts ?? []);
        $cascade = $c->cascade();

        $stop = match (true) {
            ! $contact => 'invalid_phone',
            (bool) $contact->is_blocked => 'blocked',
            ! $contact->allow_campaign => 'opted_out',
            default => null,
        };
        if ($stop) {
            if ($continuing) {
                $attempts[] = $this->entry(['key' => $r->channel ?? $cascade[0], 'type' => $r->channel_type], 'skipped', $stop);
                $r->update(['attempts' => $this->trim($attempts), 'fallback_due_at' => null]);

                return 'kept';
            }
            $r->update(['status' => CampaignContact::STATUS_SKIPPED, 'skip_reason' => $stop, 'channel' => $cascade[0], 'attempts' => $this->trim($attempts), 'fallback_due_at' => null]);

            return 'skipped';
        }

        $content = self::campaignContent($c, $template, $r->id);
        $firstReason = null;
        $failure = null;
        for ($i = $from; $i < count($cascade); $i++) {
            $ch = $this->channels->find($cascade[$i]);
            if (! $ch) {
                $attempts[] = $this->entry(['key' => $cascade[$i], 'type' => null], 'skipped', CampaignChannels::REMOVED);
                $firstReason ??= CampaignChannels::REMOVED;

                continue;
            }
            $result = $this->attempt($c, $content, $ch, $i === 0, $contact, $sender);
            $attempts[] = $this->entry($ch, $result['outcome'], $result['reason'] ?? null, $result);

            if ($result['outcome'] === 'sent') {
                $this->markSent($r, $c, $ch, $result['message'], $attempts, $i < count($cascade) - 1);

                return 'sent';
            }
            if ($result['outcome'] === 'failed') {
                $failure = [$ch, $result];
                if ($result['transient']) {
                    break; // retried later on this channel; falling back would race the retry
                }
            } else {
                $firstReason ??= $result['reason'];
            }
        }

        if ($continuing) {
            $r->update(['attempts' => $this->trim($attempts), 'fallback_due_at' => null]);

            return 'kept';
        }
        if ($failure) {
            [$ch, $result] = $failure;
            $r->update([
                'status' => CampaignContact::STATUS_FAILED, 'channel' => $ch['key'], 'channel_type' => $ch['type'], 'attempts' => $this->trim($attempts),
                'message_id' => $result['message']?->id, 'meta_message_id' => $result['message']?->wamid, 'failed_at' => now(),
                'error_code' => mb_substr((string) $result['error_code'], 0, 50), 'error_message' => $result['error_message'], 'skip_reason' => null, 'fallback_due_at' => null,
            ]);

            return 'failed';
        }
        $primary = $this->channels->find($cascade[0]);
        $r->update([
            'status' => CampaignContact::STATUS_SKIPPED, 'skip_reason' => $firstReason ?? 'unreachable', 'channel' => $cascade[0], 'channel_type' => $primary['type'] ?? null,
            'attempts' => $this->trim($attempts), 'fallback_due_at' => null,
        ]);

        return 'skipped';
    }

    /**
     * One drip step for one contact, on the campaign's channels in order (the same rules as send()). WhatsApp sends the
     * step's template; the other channels send its text. There is no delivery wait between channels for drips.
     *
     * @return array{outcome: string, reason: ?string, channel: ?string, channel_type: ?string, message: ?Message, error_code: ?string, error_message: ?string, transient: bool}
     */
    public function sendStep(Campaign $c, Contact $contact, MessageTemplate $template, ?array $variables, ?string $language, ?User $sender, string $seed): array
    {
        $out = ['outcome' => 'skipped', 'reason' => null, 'channel' => null, 'channel_type' => null, 'message' => null, 'error_code' => null, 'error_message' => null, 'transient' => false];
        $stop = match (true) {
            (bool) $contact->is_blocked => 'blocked',
            ! $contact->allow_campaign => 'opted_out',
            default => null,
        };
        if ($stop) {
            return ['reason' => $stop] + $out;
        }
        $content = [
            'template' => $template, 'variables' => $variables, 'language' => $language, 'reach_method' => Campaign::REACH_TEMPLATE,
            'body' => '', 'media_upload_id' => null, 'email_template_id' => null, 'seed' => $seed,
        ];
        $failure = null;
        foreach ($c->cascade() as $i => $key) {
            $ch = $this->channels->find($key);
            if (! $ch) {
                $out['reason'] ??= CampaignChannels::REMOVED;

                continue;
            }
            $result = $this->attempt($c, $content, $ch, $i === 0, $contact, $sender);
            $here = ['channel' => $ch['key'], 'channel_type' => $ch['type'], 'message' => $result['message'] ?? null];
            if ($result['outcome'] === 'sent') {
                return ['outcome' => 'sent', 'reason' => null] + $here + $out;
            }
            if ($result['outcome'] === 'failed') {
                $failure = ['outcome' => 'failed', 'reason' => null, 'error_code' => (string) $result['error_code'], 'error_message' => (string) $result['error_message'],
                    'transient' => (bool) $result['transient']] + $here + $out;
                if ($result['transient']) {
                    break;
                }
            } else {
                $out['reason'] ??= $result['reason'] ?? null;
                $out['channel'] ??= $ch['key'];
                $out['channel_type'] ??= $ch['type'];
            }
        }

        return $failure ?? (['reason' => $out['reason'] ?? 'unreachable'] + $out);
    }

    /**
     * Rows whose message failed after it left, or whose WhatsApp message wasn't delivered in time (all tenants): queues
     * them to go on to their next channel, throttled like a campaign send. Delivered rows stop being watched.
     */
    public static function dispatchDue(int $limit = 1000): int
    {
        CampaignContact::query()->withoutGlobalScope('business')->whereNotNull('fallback_due_at')
            ->whereIn('status', [CampaignContact::STATUS_DELIVERED, CampaignContact::STATUS_READ])->update(['fallback_due_at' => null]);

        $rows = CampaignContact::query()->withoutGlobalScope('business')->whereNotNull('fallback_due_at')
            ->where(fn ($q) => $q->where('status', CampaignContact::STATUS_FAILED)
                ->orWhere(fn ($w) => $w->where('status', CampaignContact::STATUS_SENT)->where('fallback_due_at', '<=', now())))
            ->orderBy('fallback_due_at')->limit($limit)->get(['id', 'business_id', 'campaign_id']);

        foreach ($rows->groupBy('campaign_id') as $campaignId => $group) {
            $businessId = $group->first()->business_id;
            $size = Tenant::run($businessId, function () use ($campaignId) {
                $c = Campaign::withTrashed()->find($campaignId);

                return $c ? CampaignDispatcher::chunkSizeFor($c) : CampaignDispatcher::chunkSize();
            });
            foreach (array_chunk($group->pluck('id')->all(), $size) as $index => $ids) {
                $job = new ContinueCampaignFallback($businessId, $campaignId, $ids);
                dispatch($index > 0 ? $job->delay(now()->addSeconds($index)) : $job);
            }
        }

        return $rows->count();
    }

    /** Moves watched rows on to their next channel (current tenant). */
    public function continueRows(string $campaignId, array $ids): void
    {
        $c = Campaign::query()->with('messageTemplate')->find($campaignId);
        $template = $c?->messageTemplate;
        $sender = $c?->user_id ? User::query()->find($c->user_id) : null;
        $touched = false;
        foreach (CampaignContact::query()->whereIn('id', $ids)->whereNotNull('fallback_due_at')->with('contact')->get() as $r) {
            // Claim first: a second run of the same rows does nothing.
            if (! CampaignContact::query()->whereKey($r->id)->whereNotNull('fallback_due_at')->update(['fallback_due_at' => null])) {
                continue;
            }
            if (! $c || in_array($c->status, [Campaign::STATUS_CANCELLED, Campaign::STATUS_PAUSED], true)) {
                continue;
            }
            $failed = $r->status === CampaignContact::STATUS_FAILED;
            $late = $r->status === CampaignContact::STATUS_SENT && $r->channel_type === CampaignChannels::WHATSAPP && $c->fallback_after_minutes;
            if (! $failed && ! $late) {
                continue; // watched for a failure report only, and none came
            }
            $cascade = $c->cascade();
            $at = array_search($r->channel ?? $cascade[0], $cascade, true);
            $attempts = (array) ($r->attempts ?? []);
            $attempts[] = $this->entry(['key' => $r->channel, 'type' => $r->channel_type], 'not_delivered', $failed ? 'delivery_failed' : 'not_delivered_in_time',
                ['error_code' => $failed ? $r->error_code : null, 'error_message' => $failed ? $r->error_message : null]);
            $r->attempts = $attempts;
            $this->send($r, $c, $template, $sender, $at === false ? count($cascade) : $at + 1, true);
            $touched = true;
        }
        if ($touched && $c) {
            app(CampaignStatsService::class)->refreshStats($c->id);
        }
    }

    // ── one channel ──────────────────────────────────────────────────────────

    /** @return array{outcome: string, reason?: ?string, message?: ?Message, error_code?: ?string, error_message?: ?string, transient?: bool} */
    private function attempt(Campaign $c, array $content, array $ch, bool $primary, Contact $contact, ?User $sender): array
    {
        if ($why = $this->channels->unavailable($ch)) {
            return ['outcome' => 'skipped', 'reason' => $why];
        }
        $whatsapp = $ch['type'] === CampaignChannels::WHATSAPP;
        $needsWindow = CampaignChannels::needsWindow($ch['type'], $primary, $content['reach_method'], (bool) $content['template']);
        $useTemplate = $whatsapp && ! $needsWindow;
        if ($why = $this->channels->reason($ch, $contact, $needsWindow)) {
            return ['outcome' => 'skipped', 'reason' => $why];
        }

        try {
            $outbound = app(OutboundMessageService::class);
            if ($whatsapp) {
                $conversation = app(ConversationService::class)->findOrCreateForContact($contact);
                if ($useTemplate) {
                    $template = $content['template'];
                    if (! $template) {
                        return $this->failed('TEMPLATE_MISSING', 'Template missing on campaign.');
                    }
                    $tpl = $template;
                    if ($content['language'] && $content['language'] !== $template->language) {
                        $tpl = clone $template;
                        $tpl->language = $content['language'];
                    }
                    $components = $this->builder->build($tpl, $content['variables'], $contact, $content['seed']);

                    return $this->fromMessage($outbound->sendTemplate($conversation, $tpl, $components, $sender, 'campaign'));
                }
            } else {
                $identity = $this->channels->identity($ch, $contact);
                if (! $identity) {
                    return ['outcome' => 'skipped', 'reason' => CampaignChannels::ADDRESS_TAKEN];
                }
                // Replies on this channel go out through the connection the campaign used.
                $identity->forceFill(['last_seen_at' => now()])->save();
                $conversation = app(ConversationService::class)->findOrCreateOnChannel($contact, $ch['type']);
            }

            $text = $this->text($content, $contact);
            $media = $content['media_upload_id'] && CampaignChannels::supportsMedia($ch['type']) ? MediaUpload::query()->find($content['media_upload_id']) : null;
            $extra = [];
            if ($ch['type'] === Conversation::EMAIL) {
                [$text, $email] = $this->email($c, $content, $contact, $text);
                $extra['payload'] = ['email' => $email];
            }
            if ($text === '' && ! $media) {
                return $this->failed('EMPTY_MESSAGE', 'Message body is empty.');
            }

            return $this->fromMessage($media
                ? $outbound->sendMedia($conversation, self::mediaType($media), $media, $text, $sender, 'campaign', $extra)
                : $outbound->sendText($conversation, $text, $sender, 'campaign', $extra));
        } catch (\Throwable $e) {
            Log::warning('Campaign recipient send failed', ['campaign_id' => $c->id, 'recipient_id' => $r->id, 'channel' => $ch['type'], 'error' => $e->getMessage()]);

            return $this->failed('SEND_ERROR', $e->getMessage());
        }
    }

    /** The written text with its wordings and contact fields; a template campaign (or drip step) falls back to the template's text. */
    private function text(array $content, Contact $contact): string
    {
        $body = (string) $content['body'];
        if (trim($body) !== '') {
            return trim(ContactText::fill(ContactText::vary($body, $content['seed']), $contact));
        }
        $template = $content['template'];
        if (! $template) {
            return '';
        }

        return trim(OutboundMessageService::renderTemplateBody($template, $this->builder->build($template, $content['variables'], $contact, $content['seed'])));
    }

    /**
     * Campaign mail: the subject set on the campaign (or its email template's, which then also gives the mail), and the
     * unsubscribe link. With a subject the mail starts a new thread (older campaigns without one keep the driver's default).
     *
     * @return array{0: string, 1: array<string, mixed>} the text, and payload.email
     */
    private function email(Campaign $c, array $content, Contact $contact, string $text): array
    {
        $email = ['unsubscribe' => [
            'link' => EmailUnsubscribe::pageUrl($c->business_id, $contact->id),
            'one_click' => EmailUnsubscribe::oneClickUrl($c->business_id, $contact->id),
        ]];
        $subject = trim(ContactText::fill((string) $c->email_subject, $contact));
        $template = $content['email_template_id'] ? EmailTemplate::query()->find($content['email_template_id']) : null;
        if ($template) {
            $r = app(EmailTemplateRenderer::class)->renderFor($template, $contact, Business::query()->find($c->business_id));
            $subject = $subject !== '' ? $subject : $r['subject'];
            $email += ['html' => $r['html'], 'template_id' => $template->id, 'template_name' => $template->name];
            $text = $r['text'] !== '' ? $r['text'] : $text;
        }
        if ($subject !== '') {
            $email['subject'] = mb_substr((string) preg_replace('/\s+/', ' ', $subject), 0, 255);
        }

        return [$text, $email];
    }

    /** What a one-off campaign sends. */
    private static function campaignContent(Campaign $c, ?MessageTemplate $template, string $seed): array
    {
        return [
            'template' => $template, 'variables' => $c->template_variables, 'language' => $c->template_language,
            'reach_method' => $c->reach_method, 'body' => (string) $c->message_body, 'media_upload_id' => $c->media_upload_id,
            'email_template_id' => $c->email_template_id, 'seed' => $seed,
        ];
    }

    private function fromMessage(Message $m): array
    {
        if ($m->status === 'failed') {
            $code = (string) ($m->error_code ?: 'SEND_FAILED');
            $text = (string) ($m->error_message ?: 'The channel refused the message.');

            return ['outcome' => 'failed', 'message' => $m, 'error_code' => $code, 'error_message' => $text, 'transient' => self::transient($code, $text)];
        }

        return ['outcome' => 'sent', 'message' => $m];
    }

    private function failed(string $code, string $message): array
    {
        return ['outcome' => 'failed', 'message' => null, 'error_code' => $code, 'error_message' => $message, 'transient' => false];
    }

    /** Throttling, or the service could not be reached: worth trying again on the same channel. */
    public static function transient(string $code, string $message): bool
    {
        return in_array($code, self::TRANSIENT_CODES, true)
            || ($code === 'SEND_FAILED' && preg_match('/could not (be )?reach|try again in a moment/i', $message) === 1);
    }

    private function markSent(CampaignContact $r, Campaign $c, array $ch, Message $m, array $attempts, bool $more): void
    {
        $waitForDelivery = $ch['type'] === CampaignChannels::WHATSAPP && $c->fallback_after_minutes;
        $r->update([
            'status' => in_array($m->status, ['delivered', 'read'], true) ? $m->status : CampaignContact::STATUS_SENT,
            'channel' => $ch['key'], 'channel_type' => $ch['type'], 'attempts' => $this->trim($attempts),
            'message_id' => $m->id, 'meta_message_id' => $m->wamid, 'sent_at' => $m->sent_at ?? now(),
            'delivered_at' => $m->delivered_at, 'read_at' => $m->read_at,
            'error_code' => null, 'error_message' => null, 'skip_reason' => null, 'failed_at' => null,
            'fallback_due_at' => $more ? now()->addMinutes($waitForDelivery ? (int) $c->fallback_after_minutes : self::WATCH_MINUTES) : null,
        ]);
    }

    private function entry(array $ch, string $outcome, ?string $reason, array $result = []): array
    {
        return array_filter([
            'channel' => $ch['key'] ?? null, 'channel_type' => $ch['type'] ?? null, 'outcome' => $outcome, 'reason' => $reason,
            'error_code' => isset($result['error_code']) ? (string) $result['error_code'] : null,
            'error_message' => isset($result['error_message']) ? mb_substr((string) $result['error_message'], 0, 300) : null,
            'at' => now()->toIso8601String(),
        ], fn ($v) => $v !== null);
    }

    private function trim(array $attempts): array
    {
        return array_slice(array_values($attempts), -self::MAX_ATTEMPTS_KEPT);
    }

    private static function mediaType(MediaUpload $m): string
    {
        return match (strtok((string) $m->mime_type, '/')) {
            'image' => 'image', 'video' => 'video', 'audio' => 'audio', default => 'document',
        };
    }
}
