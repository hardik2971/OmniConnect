<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Jobs\Campaigns\DispatchCampaign;
use App\Models\Campaign;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Growth\GrowthTestCase;

/** The campaign wizard and list, driven with the exact bodies omniconnect-front sends (campaign-wizard.tsx toBody()). */
class CampaignWizardContractTest extends GrowthTestCase
{
    /** campaign-wizard.tsx toBody() for a single send. */
    private function wizardBody(string $templateId, array $audience, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Spring sale',
            'channel' => 'whatsapp',
            'campaign_type' => 'single_send',
            'drip_id' => null,
            'segment_id' => null,
        ], $audience, [
            'reach_method' => 'template',
            'message_template_id' => $templateId,
            'template_language' => 'en',
            'template_variables' => ['body' => ['{{contact.name}}', 'SAVE20']],
            'schedule_type' => 'now',
            'scheduled_at' => null,
            'timezone' => 'Asia/Kolkata',
            'auto_retry_enabled' => false,
        ], $overrides);
    }

    private function tag(string $name, array $contacts): string
    {
        return $this->inTenant(function () use ($name, $contacts) {
            $tag = Tag::create(['name' => $name]);
            foreach ($contacts as $c) {
                $c->tags()->attach($tag->id);
            }

            return $tag->id;
        });
    }

    public function test_tags_options_feed_the_audience_picker_and_every_audience_type_creates(): void
    {
        $this->createTenant();
        $template = $this->makeTemplate('promo', ['components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, use {{2}}', 'example' => ['body_text' => [['Asha', 'CODE10']]]]]]);
        $a = $this->makeContact('919800000001', ['name' => 'Asha']);
        $b = $this->makeContact('919800000002', ['name' => 'Bala']);
        $this->makeContact('919800000003', ['name' => 'Chitra', 'allow_campaign' => false]);
        $vip = $this->tag('vip', [$a, $b]);

        // The picker reads /tags/names: [{id, name}] (rendering these objects as text crashed the wizard).
        $names = $this->getJson('/api/v1/tags/names', $this->authHeaders())->assertOk()->json('data');
        $this->assertSame([['id' => $vip, 'name' => 'vip']], array_map(fn ($t) => ['id' => $t['id'], 'name' => $t['name']], $names));

        // Audience counts with each spec the wizard sends.
        $this->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'all_contacts', 'segment_id' => null], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.audience_total', 3)->assertJsonPath('data.eligible_count', 2)->assertJsonPath('data.opted_out_count', 1);
        $this->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'tags', 'segment_id' => null, 'tag_ids' => [$vip]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.eligible_count', 2);
        $this->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'contact_list', 'segment_id' => null, 'contact_ids' => [$a->id]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.eligible_count', 1);

        // A segment built by segments-view.tsx ("has tag").
        $segment = $this->postJson('/api/v1/segments', ['name' => 'VIPs', 'description' => '', 'rules' => [
            'match' => 'all', 'conditions' => [['field' => 'tag', 'operator' => 'has', 'value' => 'vip']],
        ]], $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'segment', 'segment_id' => $segment], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.eligible_count', 2);

        foreach ([
            ['audience_type' => 'all_contacts'],
            ['audience_type' => 'tags', 'tag_ids' => [$vip]],
            ['audience_type' => 'contact_list', 'contact_ids' => [$a->id, $b->id]],
            ['audience_type' => 'segment', 'segment_id' => $segment],
        ] as $audience) {
            $res = $this->postJson('/api/v1/campaigns', $this->wizardBody($template->id, $audience), $this->authHeaders());
            $res->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.audience_type', $audience['audience_type']);
            if ($audience['audience_type'] === 'tags') {
                $res->assertJsonPath('data.tag_ids', [$vip]);
            }
        }

        // "Save as draft" sends schedule_type later with no date.
        $this->postJson('/api/v1/campaigns', $this->wizardBody($template->id, ['audience_type' => 'all_contacts'], ['schedule_type' => 'later', 'scheduled_at' => null]), $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.status', 'draft');

        // Tags audience without tags is refused.
        $this->postJson('/api/v1/campaigns', $this->wizardBody($template->id, ['audience_type' => 'tags', 'tag_ids' => []]), $this->authHeaders())->assertStatus(422);
    }

    public function test_send_now_schedule_unschedule_and_list_tabs(): void
    {
        $this->createTenant();
        $template = $this->makeTemplate('promo', ['components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, use {{2}}', 'example' => ['body_text' => [['Asha', 'CODE10']]]]]]);
        $this->makeContact('919800000001');
        $this->makeContact('919800000002');
        Queue::fake();

        // Send now: create, then POST send-now (what the wizard does).
        $now = $this->postJson('/api/v1/campaigns', $this->wizardBody($template->id, ['audience_type' => 'all_contacts']), $this->authHeaders())->json('data.id');
        $this->postJson("/api/v1/campaigns/{$now}/send-now", [], $this->authHeaders())->assertOk()->assertJsonPath('data.status', 'sending');
        Queue::assertPushed(DispatchCampaign::class, 1);

        // Schedule: create (schedule_type later), then POST schedule {scheduled_at, timezone}.
        $at = now()->addDay()->toIso8601String();
        $later = $this->postJson('/api/v1/campaigns', $this->wizardBody($template->id, ['audience_type' => 'all_contacts'], ['name' => 'Later', 'schedule_type' => 'later', 'scheduled_at' => $at]), $this->authHeaders())->json('data.id');
        $this->postJson("/api/v1/campaigns/{$later}/schedule", ['scheduled_at' => $at, 'timezone' => 'Asia/Kolkata'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'scheduled');

        // Unschedule returns it to draft; a second call is refused (400, like other campaign state errors); a sending campaign can't be unscheduled.
        $this->postJson("/api/v1/campaigns/{$later}/unschedule", [], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.scheduled_at', null);
        $this->postJson("/api/v1/campaigns/{$later}/unschedule", [], $this->authHeaders())->assertStatus(400);
        $this->postJson("/api/v1/campaigns/{$now}/unschedule", [], $this->authHeaders())->assertStatus(400);

        // A finished campaign, for the "Sent" tab.
        $this->inTenant(fn () => DB::table('campaigns')->where('id', $now)->update(['status' => Campaign::STATUS_SENT]));

        // List tabs: the front filters with status=sending / sent / draft / scheduled.
        $this->getJson('/api/v1/campaigns?status=sent', $this->authHeaders())->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $now)->assertJsonStructure(['data' => [['website_clicks', 'audience_type', 'tag_ids']]]);
        $this->getJson('/api/v1/campaigns?status=draft', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/v1/campaigns?status=sending', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 0);

        // Overview cards read nested limits and counters.
        $this->getJson('/api/v1/campaigns/overview/limits', $this->authHeaders())->assertOk()
            ->assertJsonStructure(['data' => ['daily_limit' => ['limit', 'used', 'tier'], 'messaging_quality' => ['rating']]]);
        $this->getJson('/api/v1/campaigns/overview/stats', $this->authHeaders())->assertOk()
            ->assertJsonStructure(['data' => ['counters' => ['sent', 'delivered', 'read', 'replied', 'failed']]]);

        // Details page: recipients come back as {counts, recipients[...]} with contact_id rows.
        $this->getJson("/api/v1/campaigns/{$now}/recipients?group=sent", $this->authHeaders())->assertOk()
            ->assertJsonStructure(['data' => ['counts' => ['sent', 'not_sent', 'total'], 'recipients']]);
    }
}
