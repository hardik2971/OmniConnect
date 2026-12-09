<?php

namespace App\Services\Sequences;

use App\Jobs\Sequences\SendSequenceStep;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Sequence;
use App\Models\SequenceRecipient;
use App\Models\SequenceRecipientStep;
use App\Models\SequenceStep;
use App\Services\Campaigns\DripSchedule;
use App\Services\Campaigns\TemplateComponentBuilder;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sequence runtime (port of sequence-engine.service). Only the step a recipient is waiting on is
 * ever queued: a delayed SendSequenceStep job; when it sends, the next step is scheduled from the
 * actual send time, so delays stack across the journey.
 */
class SequenceEngine
{
    /** Re-aligning a step outside its window never re-queues sooner than this. */
    public const MIN_DEFER_SECONDS = 60;

    /** How often a held step of a paused sequence checks whether the sequence was resumed. */
    public const PAUSED_RECHECK_SECONDS = 900;

    public function __construct(
        private SequenceService $sequences,
        private TemplateComponentBuilder $builder,
    ) {}

    /**
     * Start $sequenceId for a contact's conversation (called by the rules engine). Supersedes any
     * other active sequence for the contact and queues the first step.
     */
    public function startRecipient(string $businessId, string $conversationId, string $contactId, string $sequenceId, ?string $sourceRef = null): void
    {
        Tenant::run($businessId, function () use ($conversationId, $contactId, $sequenceId, $sourceRef) {
            $sequence = Sequence::query()->where('is_active', true)->find($sequenceId);
            if (! $sequence) {
                Log::warning('[sequence-engine] sequence not found or inactive', ['sequence_id' => $sequenceId]);

                return;
            }
            $steps = $this->sequences->enabledSteps($sequenceId);
            if ($steps->isEmpty()) {
                Log::warning('[sequence-engine] sequence has no enabled steps', ['sequence_id' => $sequenceId]);

                return;
            }
            if (! Conversation::query()->whereKey($conversationId)->exists() || ! Contact::query()->whereKey($contactId)->exists()) {
                return;
            }

            $now = now();
            $recipient = SequenceRecipient::create([
                'sequence_id' => $sequenceId,
                'contact_id' => $contactId,
                'conversation_id' => $conversationId,
                'status' => SequenceRecipient::STATUS_ACTIVE,
                'current_step_order' => $steps->first()->sort_order,
                'next_send_at' => null,
                'triggered_by_rule_id' => $sourceRef ? Str::limit($sourceRef, 64, '') : null,
                'started_at' => $now,
            ]);

            $this->stopActiveForContact($contactId, 'superseded', $recipient->id);
            $this->scheduleStep($recipient, $steps->first(), $now);
        });
    }

    /** Stop the contact's active sequences whose stop_on_reply is set (inbound webhook). */
    public function stopOnCustomerReply(string $contactId): int
    {
        $ids = SequenceRecipient::query()->where('contact_id', $contactId)->where('status', SequenceRecipient::STATUS_ACTIVE)
            ->whereHas('sequence', fn ($q) => $q->where('stop_on_reply', true))->pluck('id')->all();
        $this->stopRecipients($ids, 'customer_reply');

        return count($ids);
    }

    /** Queued job body: send one step for one recipient, then schedule the next. */
    public function processStep(string $recipientId, string $stepId): void
    {
        $recipient = SequenceRecipient::query()->where('status', SequenceRecipient::STATUS_ACTIVE)->find($recipientId);
        if (! $recipient) {
            return;
        }
        $delivery = SequenceRecipientStep::query()->where('sequence_recipient_id', $recipientId)->where('sequence_step_id', $stepId)->first();
        if (! $delivery || $delivery->status !== 'pending') {
            return;
        }
        if ($delivery->scheduled_at && $delivery->scheduled_at->gt(now()->addSeconds(5))) {
            return; // superseded by a later reschedule
        }

        $step = SequenceStep::query()->find($stepId);
        if (! $step) {
            $delivery->update(['status' => 'failed', 'failed_at' => now(), 'error_message' => 'Sequence step missing.']);
            $this->fail($recipient);

            return;
        }

        $now = now();
        // A paused sequence holds its journeys: re-check later instead of sending.
        $sequence = Sequence::withTrashed()->find($recipient->sequence_id);
        if (! $sequence || $sequence->trashed()) {
            $delivery->update(['status' => 'skipped', 'skip_reason' => 'sequence_deleted']);
            $this->fail($recipient);

            return;
        }
        if (! $sequence->is_active) {
            $this->queueStep($recipient, $step, $now->copy()->addSeconds(self::PAUSED_RECHECK_SECONDS));

            return;
        }
        if (! DripSchedule::isWithinStepSchedule($now, $step, DripSchedule::DEFAULT_TIMEZONE)) {
            $aligned = DripSchedule::alignToStepSchedule($now, $step, DripSchedule::DEFAULT_TIMEZONE);
            $earliest = $now->copy()->addSeconds(self::MIN_DEFER_SECONDS);
            $this->queueStep($recipient, $step, $aligned->gt($earliest) ? $aligned : $earliest);

            return;
        }

        [$message, $error] = $this->send($recipient, $step);

        if ($message && $message->status !== 'failed') {
            $sentAt = now();
            $delivery->update([
                'status' => 'sent', 'message_id' => $message->id, 'meta_message_id' => $message->wamid, 'sent_at' => $sentAt,
                'error_code' => null, 'error_message' => null, 'skip_reason' => null,
            ]);
            $active = SequenceRecipient::query()->where('status', SequenceRecipient::STATUS_ACTIVE)->find($recipient->id);
            if (! $active) {
                return; // a reply stopped it while this send was in flight
            }
            $next = $this->sequences->nextEnabledStep($active->sequence_id, $step->id);
            if ($next) {
                $this->scheduleStep($active, $next, $sentAt);
            } else {
                $active->update(['status' => SequenceRecipient::STATUS_COMPLETED, 'completed_at' => $sentAt, 'next_send_at' => null]);
            }

            return;
        }

        Log::warning('[sequence-engine] step send failed', ['recipient_id' => $recipientId, 'step_id' => $stepId, 'error' => $error]);
        $delivery->update([
            'status' => 'failed', 'failed_at' => now(), 'message_id' => $message?->id,
            'error_code' => $message?->error_code, 'error_message' => $message?->error_message ?? $error ?? 'Failed to send sequence step.',
        ]);
        $this->fail($recipient);
    }

    /** Queue $step to run its delay after $anchor (the previous step's actual send time). */
    public function scheduleStep(SequenceRecipient $recipient, SequenceStep $step, CarbonInterface $anchor): void
    {
        $this->queueStep($recipient, $step, DripSchedule::computeNextSendAt($anchor, $step, DripSchedule::DEFAULT_TIMEZONE));
    }

    private function queueStep(SequenceRecipient $recipient, SequenceStep $step, CarbonInterface $sendAt): void
    {
        $delivery = SequenceRecipientStep::query()->firstOrCreate(
            ['sequence_recipient_id' => $recipient->id, 'sequence_step_id' => $step->id],
            ['status' => 'pending', 'scheduled_at' => $sendAt]
        );
        if ($delivery->status === 'sent') {
            return;
        }
        $delivery->update(['status' => 'pending', 'scheduled_at' => $sendAt]);
        $recipient->update(['current_step_order' => $step->sort_order, 'next_send_at' => $sendAt]);

        $job = new SendSequenceStep($recipient->business_id, $recipient->id, $step->id);
        $delay = DripSchedule::delaySecondsUntil($sendAt);
        dispatch($delay > 0 ? $job->delay($delay) : $job);
    }

    /** @return array{0: ?Message, 1: ?string} */
    private function send(SequenceRecipient $recipient, SequenceStep $step): array
    {
        $conversation = Conversation::query()->with('contact')->find($recipient->conversation_id);
        if (! $conversation || ! $conversation->contact) {
            return [null, 'Conversation not found.'];
        }
        $outbound = app(OutboundMessageService::class);

        try {
            if ($step->step_type === 'text') {
                $text = trim((string) (MaterialLookup::text((string) $step->text_material_id)['content'] ?? ''));

                return $text === '' ? [null, 'Text material is empty or missing.'] : [$outbound->sendText($conversation, $text, null, 'bot'), null];
            }

            if ($step->step_type === 'template') {
                $template = MessageTemplate::query()->find($step->message_template_id);
                if (! $template) {
                    return [null, 'Template missing.'];
                }
                if ($step->template_language && $step->template_language !== $template->language) {
                    $template = clone $template;
                    $template->language = $step->template_language;
                }
                $components = $this->builder->build($template, $step->template_variables, $conversation->contact);

                return [$outbound->sendTemplate($conversation, $template, $components, null, 'bot'), null];
            }

            return $this->sendMedia($conversation, $step);
        } catch (\Throwable $e) {
            return [null, $e->getMessage()];
        }
    }

    /** Media steps go through the inbox's OutboundMessageService (stored upload when the material has one). */
    private function sendMedia(Conversation $conversation, SequenceStep $step): array
    {
        $material = MaterialLookup::media((string) $step->media_material_id);
        if (! $material) {
            return [null, 'Media material is missing.'];
        }
        $upload = ! empty($material['media_upload_id']) ? MediaUpload::query()->find($material['media_upload_id']) : null;
        $link = trim((string) ($material['url'] ?? ''));
        if (! $upload && $link === '') {
            return [null, 'Media material has no file.'];
        }
        if (! $upload && ! preg_match('#^https?://#i', $link)) {
            $link = rtrim((string) config('app.url'), '/').'/'.ltrim($link, '/');
        }
        $caption = $step->step_type === 'sticker' ? null : ($material['title'] ?? null);

        return [app(OutboundMessageService::class)->sendMedia($conversation, $step->step_type, $upload ?? $link, $caption, null, 'bot'), null];
    }

    private function fail(SequenceRecipient $recipient): void
    {
        $recipient->update(['status' => SequenceRecipient::STATUS_FAILED, 'stop_reason' => 'error', 'stopped_at' => now(), 'next_send_at' => null]);
    }

    private function stopActiveForContact(string $contactId, string $reason, ?string $exceptId = null): void
    {
        $q = SequenceRecipient::query()->where('contact_id', $contactId)->where('status', SequenceRecipient::STATUS_ACTIVE);
        if ($exceptId) {
            $q->whereKeyNot($exceptId);
        }
        $this->stopRecipients($q->pluck('id')->all(), $reason);
    }

    private function stopRecipients(array $ids, string $reason): void
    {
        if (! $ids) {
            return;
        }
        SequenceRecipientStep::query()->whereIn('sequence_recipient_id', $ids)->where('status', 'pending')
            ->update(['status' => 'skipped', 'skip_reason' => $reason]);
        SequenceRecipient::query()->whereIn('id', $ids)->update([
            'status' => SequenceRecipient::STATUS_STOPPED, 'stop_reason' => $reason, 'stopped_at' => now(), 'next_send_at' => null,
        ]);
    }
}
