<?php

namespace Tests\Feature\Growth\Analytics;

use App\Http\Middleware\EnsureEntitlement;
use App\Models\BusinessUser;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Carbon\Carbon;

/** Seed helpers shared by the analytics feature tests. */
trait AnalyticsTestHelpers
{
    protected function bootAnalytics(): void
    {
        // Fixed clock: Wed 2026-06-10 06:30 UTC (= 12:00 Asia/Kolkata).
        Carbon::setTestNow(Carbon::parse('2026-06-10 06:30:00', 'UTC'));
        $this->createTenant(['owner']);
        $this->withoutMiddleware(EnsureEntitlement::class);
    }

    protected function makeOperator(string $name = 'Olivia Operator'): User
    {
        $u = User::create(['name' => $name, 'email' => uniqid('op').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $u->id, 'roles' => ['operator'], 'accepted_at' => now()]);

        return $u;
    }

    protected function makeConversation(string $waId, array $attrs = []): Conversation
    {
        $contact = $this->makeContact($waId);

        return $this->inTenant(fn () => Conversation::create(array_merge(['contact_id' => $contact->id, 'status' => 'open'], $attrs)));
    }

    protected function makeMessage(Conversation $c, string $direction, string $at, array $attrs = []): Message
    {
        return $this->inTenant(fn () => Message::create(array_merge([
            'conversation_id' => $c->id, 'direction' => $direction, 'type' => 'text', 'text' => 'msg',
            'sender_type' => $direction === 'inbound' ? 'contact' : 'user',
            'status' => $direction === 'inbound' ? 'received' : 'delivered',
            'created_at' => Carbon::parse($at, 'UTC'), 'updated_at' => Carbon::parse($at, 'UTC'),
        ], $attrs)));
    }

    /**
     * Two operators + 4 conversations inside 2026-06-08 … 2026-06-10 (Asia/Kolkata):
     *  c1 op1 resolved by op1: created 06-08 04:00, assigned 04:00, first response +60s, resolved +3600s
     *  c2 op1 pending: created 06-09 04:00, assigned 04:00, first response +120s
     *  c3 op2 open: created 06-09 05:00, no response
     *  c4 unassigned resolved by bot: created 06-10 02:00, resolved 02:30
     */
    protected function seedInbox(): array
    {
        $op1 = $this->makeOperator('Alice');
        $op2 = $this->makeOperator('Bob');
        $t = fn (string $s) => Carbon::parse($s, 'UTC');

        $c1 = $this->makeConversation('919800000001', ['status' => 'resolved', 'assignee_id' => $op1->id,
            'created_at' => $t('2026-06-08 04:00:00'), 'assigned_at' => $t('2026-06-08 04:00:00'),
            'first_response_at' => $t('2026-06-08 04:01:00'), 'first_response_by' => $op1->id,
            'resolved_at' => $t('2026-06-08 05:00:00'), 'resolved_by' => $op1->id]);
        $c2 = $this->makeConversation('919800000002', ['status' => 'pending', 'assignee_id' => $op1->id,
            'created_at' => $t('2026-06-09 04:00:00'), 'assigned_at' => $t('2026-06-09 04:00:00'),
            'first_response_at' => $t('2026-06-09 04:02:00')]);
        $c3 = $this->makeConversation('919800000003', ['status' => 'open', 'assignee_id' => $op2->id,
            'created_at' => $t('2026-06-09 05:00:00'), 'assigned_at' => $t('2026-06-09 05:00:00')]);
        $c4 = $this->makeConversation('919800000004', ['status' => 'resolved',
            'created_at' => $t('2026-06-10 02:00:00'), 'resolved_at' => $t('2026-06-10 02:30:00')]);

        $this->makeMessage($c1, 'inbound', '2026-06-08 04:00:00');
        $this->makeMessage($c1, 'outbound', '2026-06-08 04:01:00', ['sender_id' => $op1->id, 'status' => 'read']);
        $this->makeMessage($c2, 'inbound', '2026-06-09 04:00:00');
        $this->makeMessage($c2, 'outbound', '2026-06-09 04:02:00', ['status' => 'failed']);
        $this->makeMessage($c3, 'inbound', '2026-06-09 05:00:00');

        return compact('op1', 'op2', 'c1', 'c2', 'c3', 'c4');
    }

    protected function range(): array
    {
        return ['from_date' => '2026-06-08', 'to_date' => '2026-06-10'];
    }
}
