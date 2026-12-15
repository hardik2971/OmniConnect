<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Conversation;
use App\Support\ContactText;
use Tests\Feature\Growth\GrowthTestCase;

/** Campaigns with a message written on the spot: wordings, contact fields and the 24-hour window. */
class WrittenCampaignTest extends GrowthTestCase
{
    private function body(array $extra = []): array
    {
        return $extra + ['name' => 'Today only', 'audience_type' => 'all_contacts', 'reach_method' => 'session_message', 'schedule_type' => 'now',
            'message_body' => '{Hi|Hello|Hey} {{contact.first_name}}, {today|right now} {{contact.attributes.city}} has 20% off.'];
    }

    private function texts(): array
    {
        return array_column(array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText')), 2);
    }

    public function test_only_people_who_wrote_today_get_their_own_wording(): void
    {
        $this->createTenant();
        for ($i = 0; $i < 12; $i++) {
            $contact = $this->makeContact('91980000'.(1000 + $i), ['name' => "Asha$i Rao", 'attributes' => ['city' => 'Pune']]);
            if ($i < 10) {
                $this->makeInbound($contact, 'hi');
            }
        }
        // One chat whose 24 hours are over; the other contact never wrote.
        $this->makeInbound($this->inTenant(fn () => Contact::where('wa_id', '919800001010')->first()), 'old');
        $this->inTenant(fn () => Conversation::whereHas('contact', fn ($q) => $q->where('wa_id', '919800001010'))->update(['window_expires_at' => now()->subMinute()]));

        $this->postJson('/api/v1/campaigns/audience/counts', ['audience_type' => 'all_contacts'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.eligible_count', 12)->assertJsonPath('data.window_open_count', 10);

        $id = $this->postJson('/api/v1/campaigns', $this->body(), $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();

        $texts = $this->texts();
        $this->assertCount(10, $texts);
        foreach ($texts as $text) {
            $this->assertMatchesRegularExpression('/^(Hi|Hello|Hey) Asha\d, (today|right now) Pune has 20% off\.$/', $text);
        }
        $this->assertGreaterThan(1, count(array_unique(array_map(fn ($t) => strtok($t, ' '), $texts))), 'everyone got the same wording');

        $this->inTenant(function () use ($id) {
            $this->assertSame(Campaign::STATUS_SENT, Campaign::findOrFail($id)->status);
            $this->assertSame(2, CampaignContact::where('campaign_id', $id)->where('status', 'skipped')->where('skip_reason', 'window_closed')->count());
            $this->assertSame(11, Conversation::count(), 'a skipped person must not get an empty chat');
        });
    }

    public function test_a_retry_repeats_the_same_wording(): void
    {
        $this->createTenant();
        $contact = $this->makeContact();
        $this->makeInbound($contact, 'hi');
        $id = $this->postJson('/api/v1/campaigns', $this->body(['message_body' => '{a|b|c|d|e|f|g|h} {1|2|3|4|5|6|7|8}']), $this->authHeaders())->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();
        $this->inTenant(fn () => CampaignContact::where('campaign_id', $id)->update(['status' => 'failed', 'error_code' => 'SEND_FAILED', 'failed_at' => now()]));
        $this->postJson("/api/v1/campaigns/{$id}/recipients/{$contact->id}/resend", [], $this->authHeaders())->assertOk();

        [$first, $second] = $this->texts();
        $this->assertSame($first, $second);
    }

    public function test_bad_messages_and_empty_audiences_are_refused(): void
    {
        $this->createTenant();
        $this->makeContact();
        $post = fn ($text) => $this->postJson('/api/v1/campaigns', $this->body(['message_body' => $text]), $this->authHeaders());
        $post(null)->assertStatus(422)->assertJsonValidationErrors('message_body');
        $post('{Hi|Hello there')->assertStatus(422)->assertJsonValidationErrors('message_body');
        $post('Hi {{first_name}}')->assertStatus(422)->assertJsonValidationErrors('message_body');

        $id = $post('Hi {{contact.name}}')->assertCreated()->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertStatus(400)
            ->assertJsonPath('success', false);
        $this->assertSame([], $this->texts());
        $this->inTenant(fn () => $this->assertSame(Campaign::STATUS_DRAFT, Campaign::findOrFail($id)->status));
    }

    public function test_the_old_time_zone_name_chrome_gives_in_india_is_accepted(): void
    {
        $this->createTenant();
        $this->makeContact();
        $id = $this->postJson('/api/v1/campaigns', $this->body(['timezone' => 'Asia/Calcutta']), $this->authHeaders())->assertCreated()
            ->assertJsonPath('data.timezone', 'Asia/Kolkata')->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/schedule", ['scheduled_at' => now()->addDay()->toIso8601String(), 'timezone' => 'Asia/Calcutta'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.timezone', 'Asia/Kolkata');
        $this->postJson('/api/v1/campaigns', $this->body(['timezone' => 'Asia/Nowhere']), $this->authHeaders())->assertStatus(422);
    }

    public function test_wordings_never_come_from_contact_data(): void
    {
        $contact = new Contact(['name' => '{x|y}', 'wa_id' => '919800000001', 'attributes' => ['a' => '{1|2}']]);
        $this->assertSame('Hi {x|y} {1|2}', ContactText::fill(ContactText::vary('{Hi|Hi} {{contact.name}} {{contact.attributes.a}}', 's'), $contact));
        $this->assertSame('{x|y}', ContactText::fill(ContactText::vary('{{{contact.name}}|{{contact.name}}}', 's'), $contact), 'a field may sit inside an option');
        $this->assertSame('Use {code} or {}', ContactText::vary('Use {code} or {}', 's'));
        $this->assertNull(ContactText::problem('{Hi {{contact.name}}|Hello} {code}'));
        $this->assertNotNull(ContactText::problem('Hi } there'));
    }

    public function test_template_values_can_vary_too(): void
    {
        $this->createTenant();
        $this->makeContact('919800000001', ['name' => 'Asha Rao']);
        $template = $this->makeTemplate();
        $id = $this->postJson('/api/v1/campaigns', ['name' => 'T', 'audience_type' => 'all_contacts', 'reach_method' => 'template', 'schedule_type' => 'now',
            'message_template_id' => $template->id, 'template_variables' => ['body' => ['{friend|{{contact.first_name}}}']]], $this->authHeaders())->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();
        $send = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'))[0];
        $this->assertContains($send[3][0]['parameters'][0]['text'], ['friend', 'Asha']);
    }
}
