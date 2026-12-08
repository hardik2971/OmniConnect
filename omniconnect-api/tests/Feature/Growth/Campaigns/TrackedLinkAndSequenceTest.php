<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Jobs\Sequences\SendSequenceStep;
use App\Models\SequenceRecipient;
use App\Models\SequenceRecipientStep;
use App\Models\TrackedLink;
use App\Models\TrackedLinkClick;
use App\Services\Campaigns\TrackedLinkService;
use App\Services\Sequences\SequenceEngine;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Growth\GrowthTestCase;

class TrackedLinkAndSequenceTest extends GrowthTestCase
{
    public function test_tracked_link_redirect_logs_human_clicks_only(): void
    {
        $this->createTenant();
        $template = $this->makeTemplate('linky', ['components' => [
            ['type' => 'BODY', 'text' => 'Shop now'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Open', 'url' => 'https://shop.example.com/sale']]],
        ]]);

        $components = $this->inTenant(fn () => app(TrackedLinkService::class)->applyClickTracking($template, $template->components));
        $url = $components[1]['buttons'][0]['url'];
        $this->assertStringContainsString('/api/v1/r/', $url);
        // Idempotent: re-applying reuses the same link.
        $again = $this->inTenant(fn () => app(TrackedLinkService::class)->applyClickTracking($template, $components));
        $this->assertSame($url, $again[1]['buttons'][0]['url']);

        $code = basename($url);
        $this->get("/api/v1/r/{$code}", ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Mobile'])
            ->assertStatus(302)->assertRedirect('https://shop.example.com/sale');
        $this->get("/api/v1/r/{$code}", ['User-Agent' => 'facebookexternalhit/1.1'])->assertStatus(302);

        $link = TrackedLink::query()->withoutGlobalScopes()->where('short_code', $code)->first();
        $this->assertSame(1, $link->click_count);
        $this->assertSame(1, TrackedLinkClick::query()->withoutGlobalScopes()->where('tracked_link_id', $link->id)->count());

        $this->get('/api/v1/r/unknowncode')->assertStatus(302);
    }

    public function test_sequence_start_schedules_delayed_step_job(): void
    {
        $this->createTenant();
        $contact = $this->makeContact('919800000077');
        $template = $this->makeTemplate('followup');
        $conversation = $this->makeInbound($contact, 'hi')->conversation;

        $sequence = $this->postJson('/api/v1/sequences', [
            'name' => 'Follow up',
            'steps' => [
                ['sort_order' => 1, 'step_type' => 'template', 'message_template_id' => $template->id, 'delay_value' => 2, 'delay_unit' => 'hours'],
                ['sort_order' => 2, 'step_type' => 'template', 'message_template_id' => $template->id, 'delay_value' => 1, 'delay_unit' => 'days'],
            ],
        ], $this->authHeaders())->assertCreated()->json('data');
        $this->getJson('/api/v1/sequences/names', $this->authHeaders())->assertOk()->assertJsonPath('data.0.id', $sequence['id']);

        Queue::fake();
        app(SequenceEngine::class)->startRecipient($this->business->id, $conversation->id, $contact->id, $sequence['id'], 'rule-log-1');

        Queue::assertPushed(SendSequenceStep::class, function (SendSequenceStep $job) {
            $this->assertIsInt($job->delay);
            $this->assertEqualsWithDelta(7200, $job->delay, 5);

            return true;
        });

        [$recipient, $delivery] = $this->inTenant(fn () => [
            SequenceRecipient::query()->first(),
            SequenceRecipientStep::query()->first(),
        ]);
        $this->assertSame('active', $recipient->status);
        $this->assertSame('rule-log-1', $recipient->triggered_by_rule_id);
        $this->assertSame('pending', $delivery->status);

        // When due, the job sends step 1 and schedules step 2 a day later.
        $this->travel(2)->hours();
        $this->travel(1)->minutes();
        $job = Queue::pushed(SendSequenceStep::class)->first();
        $job->handle(app(SequenceEngine::class));
        $this->assertCount(1, array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate' && $s[4] === 'bot'));
        Queue::assertPushed(SendSequenceStep::class, 2);
        $this->inTenant(fn () => $this->assertSame(2, SequenceRecipient::query()->first()->current_step_order));

        // A reply stops it.
        event(new \App\Events\Domain\InboundMessageReceived($this->makeInbound($contact, 'ok thanks')));
        $this->inTenant(fn () => $this->assertSame('stopped', SequenceRecipient::query()->first()->status));
    }

    public function test_campaign_simulation_runs_without_sending(): void
    {
        $this->createTenant();
        $run = $this->postJson('/api/v1/campaign-simulation/runs', ['count' => 150], $this->authHeaders())
            ->assertOk()->json('data');
        $this->getJson("/api/v1/campaign-simulation/runs/{$run['id']}", $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.meta_calls_reached', 150)
            ->assertJsonPath('data.chunk_count', 3);
        $this->getJson('/api/v1/campaign-simulation', $this->authHeaders())->assertOk()->assertJsonPath('data.chunk_size', 70);
        $this->assertSame([], self::$sent);
    }
}
