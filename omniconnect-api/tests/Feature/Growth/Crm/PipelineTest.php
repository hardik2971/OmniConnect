<?php

namespace Tests\Feature\Growth\Crm;

use App\Models\Deal;
use Tests\Feature\Growth\GrowthTestCase;

class PipelineTest extends GrowthTestCase
{
    private function pipeline(): array
    {
        return $this->getJson('/api/v1/pipelines', $this->authHeaders())->assertOk()->json('data.0');
    }

    private function deal(array $attrs): string
    {
        return $this->postJson('/api/v1/deals', $attrs, $this->authHeaders())->assertCreated()->json('data.id');
    }

    private function column(string $pipelineId, string $stageId, string $query = ''): array
    {
        $board = $this->getJson("/api/v1/pipelines/{$pipelineId}/board{$query}", $this->authHeaders())->assertOk()->json('data.stages');

        return collect($board)->firstWhere('id', $stageId);
    }

    public function test_a_workspace_starts_with_one_default_pipeline(): void
    {
        $this->createTenant();
        $p = $this->pipeline();
        $this->assertTrue($p['is_default']);
        $this->assertSame([20, 40, 60, 80, 100, 0], array_column($p['stages'], 'probability'));
        $this->assertSame(['open', 'open', 'open', 'open', 'won', 'lost'], array_column($p['stages'], 'type'));

        $this->getJson('/api/v1/pipelines', $this->authHeaders())->assertJsonCount(1, 'data');
    }

    public function test_stage_and_status_stay_consistent(): void
    {
        $this->createTenant();
        [$a, $b, , , $won, $lost] = $this->pipeline()['stages'];
        $id = $this->deal(['title' => 'Licence', 'stage_id' => $b['id'], 'value' => 1000]);

        $this->patchJson("/api/v1/deals/{$id}/status", ['status' => 'won'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.stage_id', $won['id'])->assertJsonPath('data.status', 'won');
        $this->assertNotNull($this->inTenant(fn () => Deal::find($id)->closed_at));

        // Reopening returns it to the open stage it came from, not to the first one.
        $this->patchJson("/api/v1/deals/{$id}/status", ['status' => 'open'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.stage_id', $b['id'])->assertJsonPath('data.closed_at', null);

        // Dragging into the lost column closes it too.
        $this->patchJson("/api/v1/deals/{$id}/move", ['stage_id' => $lost['id']], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'lost');
        $this->patchJson("/api/v1/deals/{$id}", ['stage_id' => $a['id'], 'title' => 'Licence 2'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.title', 'Licence 2');
    }

    public function test_moving_keeps_column_order(): void
    {
        $this->createTenant();
        $p = $this->pipeline();
        [$a, $b] = $p['stages'];
        [$one, $two, $three] = array_map(fn ($t) => $this->deal(['title' => $t, 'stage_id' => $a['id']]), ['1', '2', '3']);

        $this->patchJson("/api/v1/deals/{$three}/move", ['stage_id' => $a['id'], 'index' => 0], $this->authHeaders())->assertOk();
        $this->assertSame([$three, $one, $two], array_column($this->column($p['id'], $a['id'])['deals'], 'id'));

        $this->patchJson("/api/v1/deals/{$one}/move", ['stage_id' => $b['id']], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/deals/{$two}/move", ['stage_id' => $b['id'], 'index' => 0], $this->authHeaders())->assertOk();
        $this->assertSame([$two, $one], array_column($this->column($p['id'], $b['id'])['deals'], 'id'));
    }

    public function test_stats_and_filters(): void
    {
        $this->createTenant();
        $p = $this->pipeline();
        [$a, $b, , , $won, $lost] = $p['stages'];
        $contact = $this->makeContact('919800000010', ['name' => 'Meera']);
        $this->getJson("/api/v1/pipelines/{$p['id']}/stats", $this->authHeaders())->assertJsonPath('data.win_rate', null);

        $this->deal(['title' => 'Alpha', 'stage_id' => $a['id'], 'value' => 1000, 'contact_id' => $contact->id]);
        $this->deal(['title' => 'Beta', 'stage_id' => $b['id'], 'value' => 500, 'priority' => 'high', 'owner_id' => $this->user->id]);
        $this->deal(['title' => 'Gamma', 'stage_id' => $won['id'], 'value' => 300]);
        $this->deal(['title' => 'Delta', 'stage_id' => $lost['id'], 'value' => 700]);

        $this->getJson("/api/v1/pipelines/{$p['id']}/stats", $this->authHeaders())->assertOk()->assertJson(['data' => [
            'open_count' => 2, 'open_value' => 1500, 'weighted_forecast' => 400, 'won_value' => 300, 'win_rate' => 50, 'average_open_value' => 750,
        ]]);
        $this->getJson('/api/v1/deals?search=Meera', $this->authHeaders())->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.title', 'Alpha');
        $this->getJson('/api/v1/deals?owner_id=none', $this->authHeaders())->assertJsonPath('pagination.total', 3);
        $this->assertSame(0, $this->column($p['id'], $a['id'], '?priority=high')['deals_count']);
        $this->assertEquals(500, $this->column($p['id'], $b['id'], '?priority=high')['total_value']);
    }

    public function test_rotting_and_overdue_marks_apply_to_open_deals_only(): void
    {
        $this->createTenant();
        $p = $this->pipeline();
        [$a] = $p['stages'];
        $this->patchJson("/api/v1/pipeline-stages/{$a['id']}", ['rotting_days' => 7], $this->authHeaders())->assertOk();
        $id = $this->deal(['title' => 'Old', 'stage_id' => $a['id'], 'expected_close_date' => now()->addDays(2)->format('Y-m-d')]);
        $this->getJson("/api/v1/deals/{$id}", $this->authHeaders())->assertJsonPath('data.is_rotting', false)->assertJsonPath('data.is_overdue', false);

        $this->travel(8)->days();
        $this->getJson("/api/v1/deals/{$id}", $this->authHeaders())->assertJsonPath('data.is_rotting', true)->assertJsonPath('data.is_overdue', true);
        $this->patchJson("/api/v1/deals/{$id}/status", ['status' => 'won'], $this->authHeaders())
            ->assertJsonPath('data.is_rotting', false)->assertJsonPath('data.is_overdue', false);
    }

    public function test_stage_rules(): void
    {
        $this->createTenant();
        $p = $this->pipeline();
        [$a, $b, , , $won] = $p['stages'];

        $new = $this->postJson("/api/v1/pipelines/{$p['id']}/stages", ['name' => 'Under review', 'probability' => 70, 'color' => 'teal'], $this->authHeaders())->assertCreated()->json('data');
        $stages = $this->pipeline()['stages'];
        $this->assertSame('Under review', $stages[4]['name']); // before the won stage
        $this->assertSame('won', $stages[5]['type']);

        $ids = array_column($stages, 'id');
        $this->putJson("/api/v1/pipelines/{$p['id']}/stages/order", ['stage_ids' => array_slice($ids, 1)], $this->authHeaders())->assertStatus(422);
        $this->putJson("/api/v1/pipelines/{$p['id']}/stages/order", ['stage_ids' => [$ids[4], ...array_diff($ids, [$ids[4]])]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.stages.0.id', $new['id']);

        $this->deleteJson("/api/v1/pipeline-stages/{$won['id']}", [], $this->authHeaders())->assertStatus(422);
        $this->patchJson("/api/v1/pipeline-stages/{$won['id']}", ['name' => 'Signed', 'probability' => 10], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.name', 'Signed')->assertJsonPath('data.probability', 100);

        $deal = $this->deal(['title' => 'Stay', 'stage_id' => $a['id']]);
        $this->deleteJson("/api/v1/pipeline-stages/{$a['id']}", [], $this->authHeaders())->assertStatus(422);
        $this->deleteJson("/api/v1/pipeline-stages/{$a['id']}", ['move_to' => $b['id']], $this->authHeaders())->assertOk();
        $this->getJson("/api/v1/deals/{$deal}", $this->authHeaders())->assertJsonPath('data.stage_id', $b['id']);
    }

    public function test_pipelines_can_be_added_and_removed(): void
    {
        $this->createTenant();
        $default = $this->pipeline();
        $second = $this->postJson('/api/v1/pipelines', ['name' => 'Renewals'], $this->authHeaders())->assertCreated()->json('data');
        $this->postJson('/api/v1/pipelines', ['name' => 'Renewals'], $this->authHeaders())->assertStatus(422);
        $this->deleteJson("/api/v1/pipelines/{$default['id']}", [], $this->authHeaders())->assertStatus(422);

        $this->deal(['title' => 'X', 'stage_id' => $default['stages'][0]['id']]);
        $this->patchJson("/api/v1/pipelines/{$second['id']}", ['is_default' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.is_default', true);
        $this->deleteJson("/api/v1/pipelines/{$default['id']}", [], $this->authHeaders())->assertStatus(422); // has a deal
        $this->assertSame(1, collect($this->getJson('/api/v1/pipelines', $this->authHeaders())->json('data'))->where('is_default', true)->count());
    }

    public function test_roles_and_tenants_are_separated(): void
    {
        $this->createTenant();
        $stage = $this->pipeline()['stages'][0]['id'];
        $deal = $this->deal(['title' => 'Private', 'stage_id' => $stage]);
        $foreignContact = $this->makeContact('919800000077');
        $foreignUser = $this->user->id;

        $this->createTenant(['operator']);
        $this->app['auth']->forgetGuards();
        $p = $this->pipeline();
        $this->getJson("/api/v1/deals/{$deal}", $this->authHeaders())->assertNotFound();
        $this->patchJson("/api/v1/deals/{$deal}", ['title' => 'Mine'], $this->authHeaders())->assertNotFound();
        $this->deleteJson("/api/v1/deals/{$deal}", [], $this->authHeaders())->assertNotFound();
        $this->postJson('/api/v1/deals', ['title' => 'A', 'stage_id' => $stage], $this->authHeaders())->assertStatus(422);
        $own = $p['stages'][0]['id'];
        $this->postJson('/api/v1/deals', ['title' => 'A', 'stage_id' => $own, 'contact_id' => $foreignContact->id], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/v1/deals', ['title' => 'A', 'stage_id' => $own, 'owner_id' => $foreignUser], $this->authHeaders())->assertStatus(422);
        $this->deal(['title' => 'A', 'stage_id' => $own]); // operators work with deals
        $this->postJson('/api/v1/pipelines', ['name' => 'No'], $this->authHeaders())->assertForbidden(); // but don't set pipelines up

        $this->createTenant(['billing_manager']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/deals', $this->authHeaders())->assertForbidden();
    }
}
