<?php

namespace Tests\Feature\Growth\Bot;

use App\Models\BotEdge;
use App\Models\BotFlow;
use App\Models\BotNode;
use Database\Seeders\Growth\ChatbotTemplateSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Growth\GrowthTestCase;

class BotFlowApiTest extends GrowthTestCase
{
    private function graph(): array
    {
        return [
            'nodes' => [
                ['client_id' => 'n1', 'node_type' => 'message', 'is_start_node' => true, 'position_x' => 10, 'position_y' => 20, 'content_text' => 'Welcome!'],
                ['client_id' => 'n2', 'node_type' => 'question', 'content_text' => 'Your email?', 'input_type' => 'email', 'save_variable' => 'email'],
                ['client_id' => 'n3', 'node_type' => 'condition', 'conditions' => [['variable' => 'email', 'operator' => 'contains', 'value' => '@acme.com']]],
            ],
            'edges' => [
                ['source_node_id' => 'n1', 'target_node_id' => 'n2'],
                ['source_node_id' => 'n2', 'target_node_id' => 'n3', 'condition_value' => null],
            ],
        ];
    }

    public function test_create_save_graph_and_fetch(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Support bot', 'trigger_keywords' => ['help']], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.name', 'Support bot')->json('data.id');

        $this->postJson('/api/v1/bot/flows', ['name' => 'support BOT'], $this->authHeaders())->assertStatus(400);

        $this->putJson("/api/v1/bot/flows/{$flowId}/save", $this->graph(), $this->authHeaders())
            ->assertOk()->assertJsonCount(3, 'data.nodes')->assertJsonCount(2, 'data.edges');

        // Saving again replaces the graph instead of appending to it.
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", $this->graph(), $this->authHeaders())->assertOk();

        $res = $this->getJson("/api/v1/bot/flows/{$flowId}", $this->authHeaders())->assertOk();
        $nodes = collect($res->json('data.nodes'));
        $this->assertCount(3, $nodes);
        $start = $nodes->firstWhere('is_start_node', true);
        $this->assertSame('Welcome!', $start['content_text']);
        $this->assertSame([['variable' => 'email', 'operator' => 'contains', 'value' => '@acme.com']], $nodes->firstWhere('node_type', 'condition')['conditions']);
        $edge = collect($res->json('data.edges'))->firstWhere('source_node_id', $start['id']);
        $this->assertSame($nodes->firstWhere('node_type', 'question')['id'], $edge['target_node_id']);
        $this->assertSame(3, $this->inTenant(fn () => BotNode::count()));

        $this->getJson('/api/v1/bot/flows?search=Support', $this->authHeaders())
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.triggered', 0)->assertJsonCount(3, 'data.0.nodes');

        $this->patchJson("/api/v1/bot/flows/{$flowId}", ['description' => 'x', 'is_active' => false], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.is_active', false);

        // Another business can't see it.
        $this->app['auth']->forgetGuards();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->getJson("/api/v1/bot/flows/{$flowId}", $this->authHeaders())->assertNotFound();
    }

    public function test_duplicate_deep_copies_graph(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Sales'], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", $this->graph(), $this->authHeaders())->assertOk();

        $copy = $this->postJson("/api/v1/bot/flows/{$flowId}/duplicate", [], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.name', 'Copy of Sales')->json('data');
        $this->postJson("/api/v1/bot/flows/{$flowId}/duplicate", [], $this->authHeaders())->assertJsonPath('data.name', 'Copy of Sales 1');

        $this->assertNotSame($flowId, $copy['id']);
        $this->assertCount(3, $copy['nodes']);
        $this->assertCount(2, $copy['edges']);
        $copyNodeIds = collect($copy['nodes'])->pluck('id');
        foreach ($copy['edges'] as $edge) {
            $this->assertTrue($copyNodeIds->contains($edge['source_node_id']));
            $this->assertTrue($copyNodeIds->contains($edge['target_node_id']));
        }
        $originalIds = $this->inTenant(fn () => BotNode::where('flow_id', $flowId)->pluck('id'));
        $this->assertEmpty($copyNodeIds->intersect($originalIds));

        $this->deleteJson("/api/v1/bot/flows/{$flowId}", [], $this->authHeaders())->assertOk();
        $this->inTenant(function () use ($flowId) {
            $this->assertSame(0, BotNode::where('flow_id', $flowId)->count());
            $this->assertSame(0, BotEdge::where('flow_id', $flowId)->count());
            $this->assertSame(3, BotFlow::count() + 1); // two copies remain
        });
    }

    public function test_import_upload_media_settings_templates_and_webhook_test(): void
    {
        Storage::fake('public');
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);

        $imported = $this->postJson('/api/v1/bot/flows/import', ['name' => 'Imported'] + $this->graph(), $this->authHeaders())
            ->assertCreated()->assertJsonCount(3, 'data.nodes')->json('data');
        $this->postJson('/api/v1/bot/flows/import', ['name' => 'Imported'] + $this->graph(), $this->authHeaders())
            ->assertStatus(409)->assertJsonPath('data.suggested_name', 'Imported (2)');

        $media = $this->post("/api/v1/bot/flows/{$imported['id']}/upload-media",
            ['file' => UploadedFile::fake()->image('photo.jpg')], $this->authHeaders())->assertCreated()->json('data');
        $this->assertSame('image', $media['media_type']);
        Storage::disk('public')->assertExists('bot-media/'.$media['sys_filename']);
        $this->post("/api/v1/bot/flows/{$imported['id']}/upload-media",
            ['file' => UploadedFile::fake()->create('evil.exe', 10, 'application/octet-stream')], $this->authHeaders())->assertStatus(400);

        $this->getJson('/api/v1/bot/chatbot-settings', $this->authHeaders())->assertOk()->assertJsonPath('data.fallback_max_triggers', 3);
        $this->putJson('/api/v1/bot/chatbot-settings', ['fallback_enabled' => true, 'fallback_message' => 'Sorry?', 'timer_minutes' => 30, 'default_flow_id' => $imported['id']], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.fallback_message', 'Sorry?')->assertJsonPath('data.timer_minutes', 30)->assertJsonPath('data.default_flow_id', $imported['id']);
        $this->putJson('/api/v1/bot/chatbot-settings', ['fallback_max_triggers' => 99], $this->authHeaders())->assertStatus(422);

        $this->seed(ChatbotTemplateSeeder::class);
        $this->seed(ChatbotTemplateSeeder::class); // idempotent
        $templates = $this->getJson('/api/v1/chatbot-templates', $this->authHeaders())->assertOk()->json('data');
        $this->assertCount(11, $templates);
        $this->assertSame('lead-qualification', $templates[0]['slug']);
        $this->assertNotEmpty($templates[0]['flow']['nodes']);
        $this->getJson('/api/v1/chatbot-templates?search=payment', $this->authHeaders())->assertOk();

        Http::fake(['api.example.com/*' => Http::response(['data' => ['status' => 'gold', 'items' => [['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']]]], 201)]);
        $this->postJson('/api/v1/bot/webhook/test', [
            'url' => 'https://api.example.com/lookup',
            'method' => 'POST',
            'body_type' => 'raw',
            'body_template' => '{"phone":"@phone"}',
            'variables' => ['phone' => '919800000001'],
            'response_variables' => [
                ['variableName' => '@tier', 'responsePath' => 'data.status'],
                ['variableName' => 'pick', 'kind' => 'list', 'arrayPath' => 'data.items', 'labelPath' => 'name', 'valuePath' => 'id'],
            ],
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.status', 201)
            ->assertJsonPath('data.resolved_variables.0.value', 'gold')
            ->assertJsonPath('data.resolved_variables.0.target_type', 'variable')
            ->assertJsonPath('data.resolved_variables.1.options.1.label', 'B');
        Http::assertSent(fn ($r) => $r->body() === '{"phone":"919800000001"}');

        $this->postJson('/api/v1/bot/webhook/test', ['url' => 'http://169.254.169.254/latest'], $this->authHeaders())->assertStatus(400);
    }
}
