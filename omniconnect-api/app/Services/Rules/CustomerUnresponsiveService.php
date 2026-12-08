<?php

namespace App\Services\Rules;

use App\Jobs\Automation\ProcessCustomerUnresponsiveJob;
use App\Models\AutomationRule;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CustomerUnresponsiveJob;
use App\Models\Message;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * "Customer is unresponsive" follow-ups (reference: customer-unresponsive.service + RabbitMQ
 * delayed queue → Laravel delayed jobs). An outgoing agent message creates one PENDING job per
 * matching active rule; a customer reply cancels it; the delayed job re-validates and runs the
 * rule action exactly once.
 */
class CustomerUnresponsiveService
{
    public function __construct(
        private readonly RuleFilter $filter,
        private readonly RuleEngine $engine,
    ) {}

    /** Fixed, global delay before a follow-up runs (not editable per rule). */
    public static function delaySeconds(): int
    {
        return max(1, (int) config('services.automation.customer_unresponsive_delay_seconds', 600));
    }

    /** Called for an outgoing agent message. Never throws: scheduling must not break the send. */
    public function scheduleForOutgoingMessage(Message $message): void
    {
        if ($message->direction !== 'outbound' || $message->status === 'failed') {
            return;
        }
        $businessId = $message->business_id;

        try {
            Tenant::run($businessId, function () use ($message, $businessId) {
                $rules = AutomationRule::query()
                    ->where('is_active', true)
                    ->where('trigger_type', AutomationRule::TRIGGER_CUSTOMER_UNRESPONSIVE)
                    ->get();
                if ($rules->isEmpty()) {
                    return;
                }
                $conversation = Conversation::query()->find($message->conversation_id);
                $contact = $conversation ? Contact::query()->find($conversation->contact_id) : null;
                if (! $conversation || ! $contact) {
                    return;
                }
                $sentAt = $message->sent_at ?? $message->created_at ?? now();

                foreach ($rules as $rule) {
                    if (! $this->filter->matchesNonMessageTrigger($rule->filter_conditions, $conversation, $contact)) {
                        continue;
                    }
                    // Dedupe: one job per (rule, outgoing message).
                    if (CustomerUnresponsiveJob::query()->where('rule_id', $rule->id)->where('outgoing_message_id', $message->id)->exists()) {
                        continue;
                    }
                    try {
                        $job = new CustomerUnresponsiveJob;
                        $job->forceFill([
                            'business_id' => $businessId,
                            'rule_id' => $rule->id,
                            'conversation_id' => $conversation->id,
                            'contact_id' => $contact->id,
                            'outgoing_message_id' => $message->id,
                            'outgoing_message_sent_at' => $sentAt,
                            'status' => CustomerUnresponsiveJob::STATUS_PENDING,
                        ])->save();
                    } catch (UniqueConstraintViolationException) {
                        continue;
                    }

                    ProcessCustomerUnresponsiveJob::dispatch($job->id, $businessId)->delay(now()->addSeconds(self::delaySeconds()));
                    Log::info('[customer-unresponsive] pending job created', ['job_id' => $job->id, 'rule_id' => $rule->id]);
                }
            });
        } catch (\Throwable $e) {
            Log::error('[customer-unresponsive] failed to create follow-up job(s)', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }
    }

    /** A customer replied: cancel pending follow-ups whose outgoing message predates the reply. */
    public function cancelOnCustomerReply(Conversation $conversation, \DateTimeInterface $repliedAt): int
    {
        try {
            return CustomerUnresponsiveJob::withoutGlobalScope('business')
                ->where('business_id', $conversation->business_id)
                ->where('conversation_id', $conversation->id)
                ->where('contact_id', $conversation->contact_id)
                ->where('status', CustomerUnresponsiveJob::STATUS_PENDING)
                ->where('outgoing_message_sent_at', '<', $repliedAt->format('Y-m-d H:i:s.u'))
                ->update(['status' => CustomerUnresponsiveJob::STATUS_CANCELLED, 'cancelled_at' => $repliedAt->format('Y-m-d H:i:s.u'), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('[customer-unresponsive] failed to cancel jobs on customer reply', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** Worker entry: atomically claim the PENDING row, re-validate, run the action once. */
    public function process(string $jobId): void
    {
        $claimed = CustomerUnresponsiveJob::withoutGlobalScope('business')
            ->whereKey($jobId)
            ->where('status', CustomerUnresponsiveJob::STATUS_PENDING)
            ->update(['status' => CustomerUnresponsiveJob::STATUS_PROCESSING, 'updated_at' => now()]);
        if ($claimed === 0) {
            return;
        }
        $job = CustomerUnresponsiveJob::withoutGlobalScope('business')->find($jobId);
        if (! $job) {
            return;
        }

        Tenant::run($job->business_id, function () use ($job) {
            $cancel = fn (?\DateTimeInterface $at) => $job->forceFill(['status' => CustomerUnresponsiveJob::STATUS_CANCELLED, 'cancelled_at' => $at])->save();

            try {
                $rule = AutomationRule::query()
                    ->whereKey($job->rule_id)
                    ->where('is_active', true)
                    ->where('trigger_type', AutomationRule::TRIGGER_CUSTOMER_UNRESPONSIVE)
                    ->first();
                if (! $rule) {
                    $cancel(null);

                    return;
                }
                $conversation = Conversation::query()->find($job->conversation_id);
                $contact = Contact::query()->find($job->contact_id);
                if (! $conversation || ! $contact) {
                    $cancel(null);

                    return;
                }
                $replied = Message::query()
                    ->where('conversation_id', $job->conversation_id)
                    ->where('direction', 'inbound')
                    ->where('created_at', '>', $job->outgoing_message_sent_at->format('Y-m-d H:i:s.u'))
                    ->exists();
                if ($replied) {
                    $cancel(now());

                    return;
                }

                $delivered = $this->engine->executeUnresponsiveRule($rule, $conversation, $contact);
                $job->forceFill($delivered
                    ? ['status' => CustomerUnresponsiveJob::STATUS_EXECUTED, 'executed_at' => now()]
                    : ['status' => CustomerUnresponsiveJob::STATUS_FAILED])->save();
            } catch (\Throwable $e) {
                // One-time semantics: never retry.
                $job->forceFill(['status' => CustomerUnresponsiveJob::STATUS_FAILED])->save();
                Log::error('[customer-unresponsive] follow-up execution failed', ['job_id' => $job->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
