<?php

namespace Tests\Feature\Growth\Bot;

use App\Models\ChatbotSettings;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationBotSession;
use App\Models\Message;
use App\Services\Bot\BotEngine;
use Tests\Feature\Growth\GrowthTestCase;

class BotEngineTest extends GrowthTestCase
{
    /** Flow: keyword "hi" → welcome text → button question (Sales|Support) → reply echo → end. */
    private function makeFlow(): string
    {
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Welcome', 'trigger_keywords' => ['hi', 'Hello']], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            'nodes' => [
                ['client_id' => 'a', 'node_type' => 'message', 'is_start_node' => true, 'content_text' => 'Welcome {{firstname}}!'],
                ['client_id' => 'b', 'node_type' => 'message', 'content_text' => 'How can we help?', 'buttons' => ['Sales', 'Support'], 'save_variable' => 'topic'],
                ['client_id' => 'c', 'node_type' => 'set_tags', 'tags' => ['bot-lead']],
                ['client_id' => 'd', 'node_type' => 'message', 'content_text' => 'Routing you to @topic.'],
            ],
            'edges' => [
                ['source_node_id' => 'a', 'target_node_id' => 'b'],
                ['source_node_id' => 'b', 'target_node_id' => 'c'],
                ['source_node_id' => 'c', 'target_node_id' => 'd'],
            ],
        ], $this->authHeaders())->assertOk();
        // New chatbots start as drafts; go live once the graph is saved.
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())->assertOk();

        return $flowId;
    }

    private function buttonReply(Contact $contact, string $id, string $title): Message
    {
        $inbound = $this->makeInbound($contact, $title);

        return $this->inTenant(function () use ($inbound, $id, $title) {
            $inbound->forceFill(['type' => 'interactive', 'payload' => ['interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]]])->save();

            return $inbound->fresh();
        });
    }

    private function sentOf(string $kind): array
    {
        return array_values(array_filter(self::$sent, fn ($s) => $s[0] === $kind));
    }

    public function test_keyword_starts_flow_buttons_advance_and_session_ends(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->makeFlow();
        $contact = $this->makeContact('919800000001', ['name' => 'Asha Rao']);
        $engine = app(BotEngine::class);

        // Not a keyword, no default flow → not consumed.
        $this->assertFalse($engine->handleInbound($this->makeInbound($contact, 'random text')));
        $this->assertSame([], self::$sent);

        $this->assertTrue($engine->handleInbound($this->makeInbound($contact, '  HELLO ')));

        $texts = $this->sentOf('out.sendText');
        $this->assertSame('Welcome Asha!', $texts[0][2]);
        $this->assertSame('bot', $texts[0][3]);
        $interactive = $this->sentOf('out.sendInteractive');
        $this->assertCount(1, $interactive);
        $this->assertSame('button', $interactive[0][2]['type']);
        $this->assertSame('How can we help?', $interactive[0][2]['body']['text']);
        $this->assertSame(['opt_1', 'opt_2'], array_column(array_column($interactive[0][2]['action']['buttons'], 'reply'), 'id'));
        $this->assertSame('bot', $interactive[0][3]);

        $conversation = $this->inTenant(fn () => Conversation::where('contact_id', $contact->id)->first());
        $this->assertTrue($conversation->is_bot_active);
        $session = $this->inTenant(fn () => ConversationBotSession::where('conversation_id', $conversation->id)->first());
        $this->assertSame('active', $session->status);
        $this->assertSame($flowId, $session->flow_id);
        $this->assertTrue($engine->hasActiveSession($conversation));

        // Tapping "Support" (opt_2) advances past the button node to the end of the flow.
        self::$sent = [];
        $this->assertTrue($engine->handleInbound($this->buttonReply($contact, 'opt_2', 'Support')));
        $this->assertSame('Routing you to Support.', $this->sentOf('out.sendText')[0][2]);

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertNotNull($session->completed_at);
        $this->assertSame('Support', $session->variables['topic']);
        $this->assertFalse($this->inTenant(fn () => $conversation->fresh()->is_bot_active));
        $this->assertFalse($engine->hasActiveSession($conversation));
        $this->assertSame(['bot-lead'], $this->inTenant(fn () => $conversation->fresh()->tags->pluck('name')->all()));
        $this->assertSame('Support', $this->inTenant(fn () => $contact->fresh()->attributes['topic']));
        // Started/ended activity lines were recorded in the timeline.
        $this->assertSame(2, $this->inTenant(fn () => Message::where('conversation_id', $conversation->id)->where('type', 'system')->count()));

        // Session over: a plain message is no longer consumed.
        $this->assertFalse($engine->handleInbound($this->makeInbound($contact, 'thanks')));
    }

    public function test_invalid_reply_uses_fallback_then_ends_after_max_triggers(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->makeFlow();
        $this->inTenant(fn () => ChatbotSettings::create(['fallback_enabled' => true, 'fallback_message' => 'Please tap a button.', 'fallback_max_triggers' => 2]));
        $contact = $this->makeContact();
        $engine = app(BotEngine::class);

        $engine->handleInbound($this->makeInbound($contact, 'hi'));
        self::$sent = [];

        $this->assertTrue($engine->handleInbound($this->makeInbound($contact, 'what?')));
        $this->assertSame('Please tap a button.', $this->sentOf('out.sendInteractive')[0][2]['body']['text']);
        $conversation = $this->inTenant(fn () => Conversation::where('contact_id', $contact->id)->first());
        $this->assertTrue($engine->hasActiveSession($conversation));

        $this->assertTrue($engine->handleInbound($this->makeInbound($contact, 'still no')));
        $this->assertFalse($engine->hasActiveSession($conversation));
        $this->assertFalse($this->inTenant(fn () => $conversation->fresh()->is_bot_active));
    }

    public function test_question_validation_condition_branch_and_trigger_endpoint(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Lead'], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            'nodes' => [
                ['client_id' => 'q', 'node_type' => 'question', 'is_start_node' => true, 'content_text' => 'Your email?', 'input_type' => 'email', 'save_variable' => 'email'],
                ['client_id' => 'c', 'node_type' => 'condition', 'conditions' => [['variable' => '@email', 'operator' => 'contains', 'value' => ['@example.com']]]],
                ['client_id' => 'vip', 'node_type' => 'message', 'content_text' => 'Hello Acme!'],
                ['client_id' => 'other', 'node_type' => 'message', 'content_text' => 'Thanks!'],
            ],
            'edges' => [
                ['source_node_id' => 'q', 'target_node_id' => 'c'],
                ['source_node_id' => 'c', 'target_node_id' => 'vip', 'condition_value' => '0'],
                ['source_node_id' => 'c', 'target_node_id' => 'other', 'condition_value' => 'default'],
            ],
        ], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())->assertOk();

        $contact = $this->makeContact();
        $conversation = $this->inTenant(fn () => Conversation::create(['contact_id' => $contact->id, 'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));

        $this->postJson("/api/v1/bot/flows/{$flowId}/trigger-conversation", ['conversation_id' => $conversation->id], $this->authHeaders())->assertOk();
        $this->assertSame('Your email?', $this->sentOf('out.sendText')[0][2]);

        $engine = app(BotEngine::class);
        self::$sent = [];
        $engine->handleInbound($this->makeInbound($contact, 'not-an-email'));
        $this->assertStringStartsWith('Please enter a valid email address.', $this->sentOf('out.sendText')[0][2]);

        self::$sent = [];
        $engine->handleInbound($this->makeInbound($contact, 'ceo@example.com'));
        $this->assertSame('Hello Acme!', $this->sentOf('out.sendText')[0][2]);
        $this->assertFalse($engine->hasActiveSession($conversation));

        // endActiveSession closes a live session and clears the bot flag.
        $engine->startSession($conversation, $flowId);
        $this->assertTrue($engine->hasActiveSession($conversation));
        $engine->endActiveSession($conversation, 'handed_off');
        $this->assertFalse($engine->hasActiveSession($conversation));
        $this->assertSame('handed_off', $this->inTenant(fn () => ConversationBotSession::first()->status));
    }

    public function test_time_delay_parks_session_and_scheduler_resumes_it(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Delay', 'trigger_keywords' => ['start']], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            'nodes' => [
                ['client_id' => 'a', 'node_type' => 'message', 'is_start_node' => true, 'content_text' => 'One'],
                ['client_id' => 'w', 'node_type' => 'time_delay', 'delay_seconds' => 60],
                ['client_id' => 'b', 'node_type' => 'message', 'content_text' => 'Two'],
            ],
            'edges' => [['source_node_id' => 'a', 'target_node_id' => 'w'], ['source_node_id' => 'w', 'target_node_id' => 'b']],
        ], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['is_active' => true], $this->authHeaders())->assertOk();

        $contact = $this->makeContact();
        app(BotEngine::class)->handleInbound($this->makeInbound($contact, 'start'));
        $this->assertSame(['One'], array_column($this->sentOf('out.sendText'), 2));
        $session = $this->inTenant(fn () => ConversationBotSession::first());
        $this->assertSame('waiting', $session->status);

        $this->artisan('bot:process-delays')->assertSuccessful();
        $this->assertSame(['One'], array_column($this->sentOf('out.sendText'), 2)); // not due yet

        $this->travel(61)->seconds();
        $this->artisan('bot:process-delays')->assertSuccessful();
        $this->assertSame(['One', 'Two'], array_column($this->sentOf('out.sendText'), 2));
        $this->assertSame('completed', $session->fresh()->status);
    }
    public function test_media_message_and_webhook_node_branching(): void
    {
        \Illuminate\Support\Facades\Storage::fake("public");
        \Illuminate\Support\Facades\Http::fake(["crm.example.com/*" => \Illuminate\Support\Facades\Http::response(["tier" => "gold"], 200)]);
        $this->createTenant(["owner"], ["trial_ends_at" => now()->addDays(14)]);
        $flowId = $this->postJson("/api/v1/bot/flows", ["name" => "Media", "trigger_keywords" => ["menu"]], $this->authHeaders())->json("data.id");
        $media = $this->post("/api/v1/bot/flows/{$flowId}/upload-media",
            ["file" => \Illuminate\Http\UploadedFile::fake()->image("menu.png")], $this->authHeaders())->assertCreated()->json("data");

        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            "nodes" => [
                ["client_id" => "m", "node_type" => "message", "is_start_node" => true, "content_text" => "Our menu",
                    "media_items" => [["bot_media_id" => $media["id"], "sys_filename" => $media["sys_filename"], "filename" => "menu.png", "media_type" => "image"]]],
                ["client_id" => "w", "node_type" => "webhook", "webhook_url" => "https://crm.example.com/tier?wa={{phone}}", "webhook_method" => "GET",
                    "webhook_expected_statuses" => ["200"], "webhook_response_variables" => [["variableName" => "@tier", "responsePath" => "tier"]]],
                ["client_id" => "ok", "node_type" => "message", "content_text" => "You are @tier"],
                ["client_id" => "ko", "node_type" => "message", "content_text" => "Lookup failed"],
            ],
            "edges" => [
                ["source_node_id" => "m", "target_node_id" => "w"],
                ["source_node_id" => "w", "target_node_id" => "ok", "condition_value" => "200"],
                ["source_node_id" => "w", "target_node_id" => "ko", "condition_value" => "default"],
            ],
        ], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/bot/flows/{$flowId}", ["is_active" => true], $this->authHeaders())->assertOk();
        $this->assertSame($media["sys_filename"], $this->inTenant(fn () => \App\Models\BotNode::where("flow_id", $flowId)->where("is_start_node", true)->first()->media_items[0]["sys_filename"]));

        $contact = $this->makeContact();
        $this->assertTrue(app(BotEngine::class)->handleInbound($this->makeInbound($contact, "menu")));

        $mediaSends = $this->sentOf("wa.sendMedia");
        $this->assertCount(1, $mediaSends);
        $this->assertSame("image", $mediaSends[0][2]);
        $this->assertSame("Our menu", $mediaSends[0][4]);
        $this->assertSame("You are gold", $this->sentOf("out.sendText")[0][2]);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), "wa=9800000001"));
        $this->assertSame(1, $this->inTenant(fn () => Message::where("type", "image")->where("sender_type", "bot")->where("status", "sent")->count()));
    }
}
