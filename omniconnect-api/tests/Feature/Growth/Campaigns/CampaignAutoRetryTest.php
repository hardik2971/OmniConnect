<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Conversation;
use App\Models\DripRecipient;
use App\Models\DripRecipientMessage;
use Tests\Feature\Growth\GrowthTestCase;

/** campaigns:retry-failed — the "Retry failed messages" switch on a campaign. */
class CampaignAutoRetryTest extends GrowthTestCase
{
    /** A finished broadcast to one contact. */
    private function sentCampaign(array $overrides = []): string
    {
        $this->createTenant();
        $this->makeContact();
        $template = $this->makeTemplate();
        $id = $this->postJson('/api/v1/campaigns', array_merge([
            'name' => 'Blast', 'audience_type' => 'all_contacts', 'reach_method' => 'template',
            'message_template_id' => $template->id, 'template_variables' => ['body' => ['x']], 'auto_retry_enabled' => true,
        ], $overrides), $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();

        return $id;
    }

    private function failDelivery(string $campaignId, string $code = '131016'): void
    {
        CampaignContact::withoutGlobalScopes()->where('campaign_id', $campaignId)
            ->update(['status' => 'failed', 'error_code' => $code, 'error_message' => 'x', 'failed_at' => now()]);
    }

    private function delivery(string $campaignId): CampaignContact
    {
        return CampaignContact::withoutGlobalScopes()->where('campaign_id', $campaignId)->sole();
    }

    private function retry(): void
    {
        $this->artisan('campaigns:retry-failed')->assertSuccessful();
    }

    private function sends(): int
    {
        return count(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'));
    }

    public function test_temporary_failure_is_retried_with_growing_delays_and_then_given_up(): void
    {
        $id = $this->sentCampaign();
        $this->failDelivery($id);

        $this->travel(14)->minutes();
        $this->retry();
        $this->assertSame(1, $this->sends(), 'too early');

        $this->travel(2)->minutes();
        $this->retry();
        $this->assertSame(2, $this->sends());
        $row = $this->delivery($id);
        $this->assertSame('sent', $row->status);
        $this->assertSame(1, $row->retry_count);
        $this->assertNull($row->error_code);
        $campaign = Campaign::withoutGlobalScopes()->find($id);
        $this->assertSame('sent', $campaign->status);
        $this->assertSame(0, $campaign->failed_count);

        // A delivered retry is not sent again.
        $this->travel(2)->hours();
        $this->retry();
        $this->assertSame(2, $this->sends());

        foreach ([60, 240, 720] as $i => $minutes) {
            $this->failDelivery($id);
            $this->travel($minutes - 1)->minutes();
            $this->retry();
            $this->assertSame(2 + $i, $this->sends());
            $this->travel(2)->minutes();
            $this->retry();
            $this->assertSame(3 + $i, $this->sends());
        }

        // Four retries used up.
        $this->failDelivery($id);
        $this->travel(23)->hours();
        $this->retry();
        $this->assertSame(5, $this->sends());
        $this->assertSame('failed', $this->delivery($id)->status);
    }

    public function test_permanent_old_and_switched_off_failures_are_not_retried(): void
    {
        $id = $this->sentCampaign();
        foreach (['131026', '131049', 'SEND_ERROR'] as $code) {
            $this->failDelivery($id, $code);
            $this->travel(20)->minutes();
            $this->retry();
        }
        $this->assertSame(1, $this->sends());

        // Failed more than a day ago.
        $this->failDelivery($id);
        $this->travel(25)->hours();
        $this->retry();
        $this->assertSame(1, $this->sends());

        // Switched off.
        Campaign::withoutGlobalScopes()->whereKey($id)->update(['auto_retry_enabled' => false]);
        $this->failDelivery($id);
        $this->travel(20)->minutes();
        $this->retry();
        $this->assertSame(1, $this->sends());
    }

    public function test_retries_stop_after_auto_retry_until_and_wait_for_a_running_campaign(): void
    {
        $id = $this->sentCampaign();
        $this->failDelivery($id);
        $this->travel(20)->minutes();

        Campaign::withoutGlobalScopes()->whereKey($id)->update(['auto_retry_until' => now()->subDays(1)->startOfDay()]);
        $this->retry();
        $this->assertSame(1, $this->sends());

        Campaign::withoutGlobalScopes()->whereKey($id)->update(['auto_retry_until' => now()->addDay()->startOfDay(), 'status' => 'sending']);
        $this->retry();
        $this->assertSame(1, $this->sends());

        Campaign::withoutGlobalScopes()->whereKey($id)->update(['status' => 'sent']);
        $this->retry();
        $this->assertSame(2, $this->sends());
    }

    public function test_failed_drip_step_is_retried_unless_the_customer_replied(): void
    {
        $this->createTenant();
        $contact = $this->makeContact();
        $template = $this->makeTemplate();
        $dripId = $this->postJson('/api/v1/drips', ['name' => 'Onboarding', 'messages' => [
            ['sort_order' => 1, 'message_template_id' => $template->id, 'delay_value' => 0, 'delay_unit' => 'minutes'],
        ]], $this->authHeaders())->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/campaigns', [
            'name' => 'Drip', 'campaign_type' => 'drip', 'drip_id' => $dripId, 'audience_type' => 'contact_list',
            'contact_ids' => [$contact->id], 'auto_retry_enabled' => true,
        ], $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();
        $this->assertSame(1, $this->sends());

        $fail = function () {
            DripRecipientMessage::withoutGlobalScopes()->update(['status' => 'failed', 'error_code' => '130429', 'failed_at' => now()]);
            DripRecipient::withoutGlobalScopes()->update(['status' => 'failed', 'stop_reason' => 'error']);
        };
        $fail();
        $this->travel(16)->minutes();
        $this->retry();
        $this->assertSame(2, $this->sends());
        $this->assertSame('completed', DripRecipient::withoutGlobalScopes()->sole()->status);
        $this->assertSame(1, DripRecipientMessage::withoutGlobalScopes()->sole()->retry_count);
        $this->assertSame('sent', Campaign::withoutGlobalScopes()->find($id)->status);

        $fail();
        $this->travel(30)->minutes();
        Conversation::withoutGlobalScopes()->where('contact_id', $contact->id)->update(['last_inbound_at' => now()]);
        $this->travel(40)->minutes();
        $this->retry();
        $this->assertSame(2, $this->sends());
    }
}
