<?php

namespace Tests\Feature\Core;

use App\Models\WhatsappFlow;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class WhatsAppFlowTest extends CoreTestCase
{
    /** @var array<int, array{method: string, url: string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Replace the base catch-all Graph fake with a Flow-API-aware one.
        Http::swap(new Factory(app('events')));
        $this->calls = [];
        Http::fake([
            'cdn.example.com/*' => Http::response($this->foreignFlowJson()),
            'graph.facebook.com/*' => fn (Request $r) => $this->graph($r),
        ]);
    }

    private function graph(Request $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        $this->calls[] = ['method' => $r->method(), 'url' => $r->url()];
        $m = $r->method();

        return match (true) {
            $m === 'POST' && str_ends_with($path, '/444555666/flows') => Http::response(['id' => 'META_FLOW_1']),
            $m === 'POST' && str_ends_with($path, '/META_FLOW_1/assets') => Http::response(['success' => true, 'validation_errors' => []]),
            $m === 'POST' && str_ends_with($path, '/META_FLOW_1/publish') => Http::response(['success' => true]),
            $m === 'GET' && str_ends_with($path, '/META_FLOW_1') => Http::response(['id' => 'META_FLOW_1', 'preview' => ['preview_url' => 'https://business.facebook.com/wa/manage/flows/1/preview/']]),
            $m === 'GET' && str_ends_with($path, '/444555666/flows') => Http::response(['data' => [
                ['id' => 'META_FLOW_1', 'name' => 'Table Booking', 'status' => 'PUBLISHED', 'categories' => ['APPOINTMENT_BOOKING']],
                ['id' => 'META_FLOW_2', 'name' => 'Feedback form', 'status' => 'PUBLISHED', 'categories' => ['SURVEY']],
                ['id' => 'META_FLOW_3', 'name' => 'Old retired', 'status' => 'DEPRECATED', 'categories' => ['OTHER']],
            ]]),
            $m === 'GET' && str_ends_with($path, '/META_FLOW_2/assets') => Http::response(['data' => [
                ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON', 'download_url' => 'https://cdn.example.com/flow2.json'],
            ]]),
            // Published flows can't be deleted on Meta — the service falls back to deprecating.
            $m === 'DELETE' && str_ends_with($path, '/META_FLOW_1') => Http::response(['error' => ['message' => 'Flow is published', 'code' => 139002]], 400),
            $m === 'POST' && str_ends_with($path, '/META_FLOW_1/deprecate') => Http::response(['success' => true]),
            default => Http::response(['error' => ['message' => 'Unexpected Graph call '.$m.' '.$path]], 400),
        };
    }

    private function foreignFlowJson(): array
    {
        return ['version' => '6.0', 'screens' => [[
            'id' => 'WELCOME', 'title' => 'Tell us', 'terminal' => true, 'data' => new \stdClass,
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [['type' => 'Form', 'name' => 'f', 'children' => [
                ['type' => 'TextInput', 'name' => 'q1', 'label' => 'Your name', 'required' => true],
                ['type' => 'RadioButtonsGroup', 'name' => 'q2', 'label' => 'Rating', 'data-source' => [['id' => 'good', 'title' => 'Good'], ['id' => 'bad', 'title' => 'Bad']]],
                ['type' => 'Footer', 'label' => 'Send', 'on-click-action' => ['name' => 'complete', 'payload' => new \stdClass]],
            ]]]],
        ]]];
    }

    private function called(string $method, string $suffix): bool
    {
        return collect($this->calls)->contains(fn ($c) => $c['method'] === $method && str_ends_with(parse_url($c['url'], PHP_URL_PATH), $suffix));
    }

    private function flowPayload(array $extra = []): array
    {
        return array_merge([
            'name' => 'Table Booking',
            'category' => 'Appointment Booking',
            'screens' => [
                ['title' => 'Your details', 'buttonLabel' => 'Next', 'fields' => [
                    ['id' => 'c1', 'type' => 'large-heading', 'label' => 'Book a table', 'required' => false],
                    ['id' => 'c2', 'type' => 'short-answer', 'label' => 'Full name', 'required' => true, 'supportingText' => 'As on your ID'],
                ]],
                ['title' => 'Preferences', 'button_label' => 'Book', 'fields' => [
                    ['type' => 'single-choice', 'label' => 'Seating', 'required' => true, 'options' => ['Indoor', 'Outdoor']],
                    ['type' => 'date', 'label' => 'Date', 'required' => true],
                ]],
            ],
        ], $extra);
    }

    public function test_create_publish_list_sync_and_delete(): void
    {
        $this->createTenant();

        // Draft create — builder payload (camelCase keys accepted), no Meta calls.
        $res = $this->api()->postJson('/api/v1/whatsapp-flows', $this->flowPayload())->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.categories', ['APPOINTMENT_BOOKING'])
            ->assertJsonPath('data.screens.0.button_label', 'Next')
            ->assertJsonPath('data.screens.0.fields.1.supporting_text', 'As on your ID')
            ->assertJsonPath('data.screens.1.fields.0.options', ['Indoor', 'Outdoor'])
            ->assertJsonPath('data.json.screens.0.id', 'SCREEN_A')
            ->assertJsonPath('data.json.screens.1.terminal', true)
            ->assertJsonPath('data.json.screens.0.layout.children.0.children.1.name', 'table_booking_full_name');
        $id = $res->json('data.id');
        $this->assertSame([], $this->calls);

        $this->api()->postJson('/api/v1/whatsapp-flows', $this->flowPayload())->assertStatus(422)->assertJsonValidationErrors('name');
        $this->api()->postJson('/api/v1/whatsapp-flows', ['name' => 'X', 'categories' => ['NOPE']])->assertStatus(422);

        // Publishing is a paid feature: no trial / plan → 403.
        $this->api()->patchJson("/api/v1/whatsapp-flows/{$id}", ['status' => 'PUBLISHED'])
            ->assertForbidden()->assertJsonPath('data.code', 'PLAN_UPGRADE_REQUIRED');
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save();

        // Publish → create + upload + publish on Meta.
        $this->api()->patchJson("/api/v1/whatsapp-flows/{$id}", ['status' => 'PUBLISHED'])->assertOk()
            ->assertJsonPath('data.status', 'PUBLISHED')
            ->assertJsonPath('data.meta_flow_id', 'META_FLOW_1')
            ->assertJsonPath('data.meta_entry_screen_id', 'SCREEN_A')
            ->assertJsonPath('data.preview_url', 'https://business.facebook.com/wa/manage/flows/1/preview/');
        $this->assertTrue($this->called('POST', '/444555666/flows'));
        $this->assertTrue($this->called('POST', '/META_FLOW_1/assets'));
        $this->assertTrue($this->called('POST', '/META_FLOW_1/publish'));

        // The row the bot engine / checkout read directly.
        $row = DB::table('whatsapp_flows')->where('id', $id)->where('business_id', $this->business->id)->first();
        $this->assertSame('META_FLOW_1', $row->meta_flow_id);
        $this->assertSame('SCREEN_A', $row->meta_entry_screen_id);

        // Published flows are read-only.
        $this->api()->patchJson("/api/v1/whatsapp-flows/{$id}", ['name' => 'Renamed'])->assertStatus(409);

        // Published list (chatbot node) — input fields only, with derived attributes.
        $this->api()->getJson('/api/v1/whatsapp-flows/published')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.meta_flow_id', 'META_FLOW_1')
            ->assertJsonPath('data.0.content_attribute', 'table_booking_flow_content')
            ->assertJsonCount(3, 'data.0.fields')
            ->assertJsonPath('data.0.fields.0.attribute', 'table_booking_full_name')
            ->assertJsonPath('data.0.fields.1.options', ['Indoor', 'Outdoor']);

        // A draft that claims "published" without Meta, to be reverted by the sync.
        $ghost = (new WhatsappFlow)->forceFill(['business_id' => $this->business->id, 'name' => 'Ghost', 'category' => 'Other', 'status' => WhatsappFlow::PUBLISHED]);
        $ghost->save();

        // Sync: META_FLOW_1 tracked (no change), META_FLOW_2 imported with screens, deprecated skipped, ghost reverted.
        $this->api()->postJson('/api/v1/whatsapp-flows/sync')->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.reverted', 1)
            ->assertJsonPath('data.linked', 0)
            ->assertJsonPath('data.synced', 2);
        $this->assertSame(WhatsappFlow::DRAFT, $ghost->fresh()->status);
        $imported = WhatsappFlow::where('meta_flow_id', 'META_FLOW_2')->firstOrFail();
        $this->assertSame('WELCOME', $imported->meta_entry_screen_id);
        $this->assertSame(['SURVEY'], $imported->categories);
        $this->assertDatabaseMissing('whatsapp_flows', ['meta_flow_id' => 'META_FLOW_3']);
        $this->api()->getJson("/api/v1/whatsapp-flows/{$imported->id}")->assertOk()
            ->assertJsonPath('data.status', 'PUBLISHED')
            ->assertJsonPath('data.screens.0.title', 'Tell us')
            ->assertJsonPath('data.screens.0.button_label', 'Send')
            ->assertJsonPath('data.screens.0.fields.1.type', 'single-choice')
            ->assertJsonPath('data.screens.0.fields.1.options', ['Good', 'Bad']);

        $this->api()->getJson('/api/v1/whatsapp-flows?per_page=10')->assertOk()->assertJsonPath('pagination.total', 3);
        $this->api()->getJson('/api/v1/whatsapp-flows?search=feedback')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->api()->getJson('/api/v1/whatsapp-flows/published')->assertJsonCount(2, 'data');

        // Delete: Meta refuses DELETE for a published flow → deprecate → local row (and screens/fields) removed.
        $screenIds = DB::table('whatsapp_flow_screens')->where('whatsapp_flow_id', $id)->pluck('id');
        $this->api()->deleteJson("/api/v1/whatsapp-flows/{$id}")->assertOk();
        $this->assertTrue($this->called('DELETE', '/META_FLOW_1'));
        $this->assertTrue($this->called('POST', '/META_FLOW_1/deprecate'));
        $this->assertDatabaseMissing('whatsapp_flows', ['id' => $id]);
        $this->assertSame(0, DB::table('whatsapp_flow_fields')->whereIn('whatsapp_flow_screen_id', $screenIds)->count());
        $this->api()->getJson("/api/v1/whatsapp-flows/{$id}")->assertNotFound();
    }

    public function test_hand_edited_json_and_ui_payload(): void
    {
        $this->createTenant();
        // The platform UI creates with { name, categories } and edits the raw Flow JSON.
        $id = $this->api()->postJson('/api/v1/whatsapp-flows', ['name' => 'Signup', 'categories' => ['SIGN_UP', 'LEAD_GENERATION']])
            ->assertCreated()->assertJsonPath('data.category', 'Sign up')->json('data.id');

        $this->api()->patchJson("/api/v1/whatsapp-flows/{$id}", ['json' => $this->foreignFlowJson()])->assertOk()
            ->assertJsonPath('data.json.screens.0.id', 'WELCOME')
            ->assertJsonPath('data.screens.0.fields.0.label', 'Your name')
            ->assertJsonPath('data.categories', ['SIGN_UP', 'LEAD_GENERATION']);
    }

    public function test_meta_not_connected_returns_409(): void
    {
        $this->createTenant(connected: false);
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save();

        $this->api()->postJson('/api/v1/whatsapp-flows/sync')->assertStatus(409)->assertJsonPath('success', false);

        // Create + publish: the flow is kept as a draft and the 409 explains why.
        $res = $this->api()->postJson('/api/v1/whatsapp-flows', $this->flowPayload(['status' => 'published']))->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.status', 'DRAFT');
        $this->assertStringContainsString('saved as a draft', $res->json('message'));
        $this->assertSame(1, WhatsappFlow::count());
        $this->assertSame([], $this->calls);
    }

    public function test_writes_require_automation_or_template_role(): void
    {
        $this->createTenant(['operator']);
        $this->api()->getJson('/api/v1/whatsapp-flows')->assertOk();
        $this->api()->postJson('/api/v1/whatsapp-flows', $this->flowPayload())->assertForbidden();
    }
}
