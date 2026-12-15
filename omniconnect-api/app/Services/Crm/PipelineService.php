<?php

namespace App\Services\Crm;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pipelines, stages and deals. A deal's status always matches its stage type: moving a deal into the
 * won/lost stage closes it, and marking it won/lost moves it there. Every pipeline has exactly one won
 * and one lost stage (they can be renamed, not removed) and at least one open stage.
 */
class PipelineService
{
    public const COLORS = ['green', 'blue', 'indigo', 'purple', 'pink', 'amber', 'teal', 'cyan', 'red', 'slate'];

    public const DEFAULT_CURRENCY = 'INR';

    /** Cards returned per board column; the column's count and total always cover every deal. */
    public const BOARD_CARDS = 100;

    private const DEFAULT_STAGES = [
        ['New inbound leads', 'blue', 20, 'open'],
        ['Discovery and qualified', 'indigo', 40, 'open'],
        ['Solution demo and trial', 'purple', 60, 'open'],
        ['Proposal and legal review', 'amber', 80, 'open'],
        ['Contract signed', 'green', 100, 'won'],
        ['Closed lost', 'red', 0, 'lost'],
    ];

    public static function currency(): string
    {
        return Business::find(Tenant::idOrFail())?->crm_currency ?: self::DEFAULT_CURRENCY;
    }

    // ── Pipelines ────────────────────────────────────────────────────────────

    /** Creates the first pipeline of a workspace. Safe against two people opening the page at once. */
    public function ensureDefault(): void
    {
        if (Pipeline::query()->exists()) {
            return;
        }
        DB::transaction(function () {
            Business::whereKey(Tenant::idOrFail())->lockForUpdate()->first();
            if (! Pipeline::query()->exists()) {
                $this->createPipeline('Sales pipeline', true);
            }
        });
    }

    public function createPipeline(string $name, bool $default = false): Pipeline
    {
        return DB::transaction(function () use ($name, $default) {
            $pipeline = Pipeline::create([
                'name' => $name,
                'is_default' => $default,
                'position' => (int) Pipeline::query()->max('position') + 1,
            ]);
            foreach (self::DEFAULT_STAGES as $i => [$stage, $color, $probability, $type]) {
                PipelineStage::create([
                    'pipeline_id' => $pipeline->id, 'name' => $stage, 'color' => $color,
                    'probability' => $probability, 'type' => $type, 'position' => $i + 1,
                ]);
            }

            return $pipeline;
        });
    }

    public function makeDefault(Pipeline $pipeline): void
    {
        DB::transaction(function () use ($pipeline) {
            Pipeline::query()->whereKeyNot($pipeline->id)->update(['is_default' => false]);
            $pipeline->update(['is_default' => true]);
        });
    }

    public function deletePipeline(Pipeline $pipeline): void
    {
        if ($pipeline->is_default) {
            throw ValidationException::withMessages(['pipeline' => 'The default pipeline can\'t be deleted. Make another pipeline the default first.']);
        }
        if ($pipeline->deals()->exists()) {
            throw ValidationException::withMessages(['pipeline' => 'This pipeline still has deals. Move or delete them first.']);
        }
        DB::transaction(function () use ($pipeline) {
            $pipeline->stages()->delete();
            $pipeline->delete();
        });
    }

    public function formatPipeline(Pipeline $pipeline): array
    {
        $pipeline->loadMissing('stages');

        return [
            'id' => $pipeline->id,
            'name' => $pipeline->name,
            'is_default' => $pipeline->is_default,
            'deals_count' => (int) ($pipeline->deals_count ?? $pipeline->deals()->count()),
            'stages' => $pipeline->stages->map(fn (PipelineStage $s) => $this->formatStage($s))->values()->all(),
        ];
    }

    // ── Stages ───────────────────────────────────────────────────────────────

    /** New stages are always open ones, placed before the first won/lost stage. */
    public function createStage(Pipeline $pipeline, array $data): PipelineStage
    {
        return DB::transaction(function () use ($pipeline, $data) {
            $stages = $pipeline->stages()->lockForUpdate()->get();
            $closing = $stages->first(fn (PipelineStage $s) => $s->type !== PipelineStage::OPEN);
            $position = $closing ? $closing->position : (int) $stages->max('position') + 1;
            $pipeline->stages()->where('position', '>=', $position)->increment('position');

            return PipelineStage::create($data + [
                'pipeline_id' => $pipeline->id, 'type' => PipelineStage::OPEN, 'position' => $position,
            ])->fresh();
        });
    }

    public function updateStage(PipelineStage $stage, array $data): PipelineStage
    {
        if ($stage->type !== PipelineStage::OPEN) {
            // A won deal is always 100 % and a lost one 0 %, and closed deals don't go stale.
            unset($data['probability'], $data['rotting_days']);
        }
        $stage->update($data);

        return $stage;
    }

    /** @param  string[]  $stageIds  every stage of the pipeline, in the new order */
    public function reorderStages(Pipeline $pipeline, array $stageIds): void
    {
        DB::transaction(function () use ($pipeline, $stageIds) {
            $current = $pipeline->stages()->lockForUpdate()->pluck('id')->all();
            if (count($stageIds) !== count($current) || array_diff($current, $stageIds)) {
                throw ValidationException::withMessages(['stage_ids' => 'Send every stage of this pipeline exactly once.']);
            }
            foreach (array_values($stageIds) as $i => $id) {
                PipelineStage::whereKey($id)->update(['position' => $i + 1]);
            }
        });
    }

    public function deleteStage(PipelineStage $stage, ?string $moveTo): void
    {
        if ($stage->type !== PipelineStage::OPEN) {
            throw ValidationException::withMessages(['stage' => 'The won and lost stages can\'t be deleted. You can rename them.']);
        }
        DB::transaction(function () use ($stage, $moveTo) {
            $siblings = PipelineStage::where('pipeline_id', $stage->pipeline_id)->lockForUpdate()->get()->where('id', '!=', $stage->id);
            if ($siblings->where('type', PipelineStage::OPEN)->isEmpty()) {
                throw ValidationException::withMessages(['stage' => 'A pipeline needs at least one open stage.']);
            }
            $deals = Deal::where('stage_id', $stage->id)->lockForUpdate()->orderBy('position')->get();
            if ($deals->isNotEmpty()) {
                $target = $siblings->where('type', PipelineStage::OPEN)->firstWhere('id', $moveTo);
                if (! $target) {
                    throw ValidationException::withMessages(['move_to' => 'Choose an open stage to move this stage\'s deals to.']);
                }
                foreach ($deals as $deal) {
                    $this->placeInStage($deal, $target, null);
                }
            }
            Deal::where('last_open_stage_id', $stage->id)->update(['last_open_stage_id' => null]);
            $stage->delete();
        });
    }

    public function formatStage(PipelineStage $s): array
    {
        return $s->only(['id', 'pipeline_id', 'name', 'color', 'probability', 'rotting_days', 'type', 'position']);
    }

    // ── Deals ────────────────────────────────────────────────────────────────

    /** @param  array  $f  pipeline_id, stage_id, status, priority, owner_id ("none" = unassigned), contact_id, search */
    public function query(array $f): Builder
    {
        $q = Deal::query()->with(['stage', 'contact:id,name', 'owner:id,name']);
        foreach (['pipeline_id', 'stage_id', 'status', 'priority', 'contact_id'] as $column) {
            if (! empty($f[$column])) {
                $q->where("deals.$column", $f[$column]);
            }
        }
        if (! empty($f['owner_id'])) {
            $f['owner_id'] === 'none' ? $q->whereNull('owner_id') : $q->where('owner_id', $f['owner_id']);
        }
        if (($search = trim((string) ($f['search'] ?? ''))) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $q->where(fn (Builder $w) => $w->where('title', 'like', $like)
                ->orWhereHas('contact', fn ($c) => $c->where('name', 'like', $like)));
        }

        return $q;
    }

    /** @param  User|null  $actor  null when a chatbot created the deal */
    public function createDeal(array $data, ?User $actor): Deal
    {
        $stage = PipelineStage::findOrFail($data['stage_id']);
        $this->assertOwner($data['owner_id'] ?? null);

        return DB::transaction(function () use ($data, $stage, $actor) {
            $deal = new Deal(array_intersect_key($data, array_flip([
                'title', 'value', 'priority', 'owner_id', 'contact_id', 'expected_close_date', 'description',
            ])));
            $deal->created_by = $actor?->id;
            $this->placeInStage($deal, $stage, null);

            return $deal->fresh(['stage', 'contact:id,name', 'owner:id,name']);
        });
    }

    public function updateDeal(Deal $deal, array $data): Deal
    {
        if (array_key_exists('owner_id', $data) && $data['owner_id'] !== $deal->owner_id) {
            $this->assertOwner($data['owner_id']);
        }
        $stageId = $data['stage_id'] ?? null;
        unset($data['stage_id']);

        return DB::transaction(function () use ($deal, $data, $stageId) {
            $deal->fill($data + ['last_activity_at' => now()])->save();
            if ($stageId && $stageId !== $deal->stage_id) {
                $this->placeInStage($deal, PipelineStage::findOrFail($stageId), null);
            }

            return $deal->fresh(['stage', 'contact:id,name', 'owner:id,name']);
        });
    }

    /** @param  int|null  $index  zero-based place in the column; null = last */
    public function move(Deal $deal, string $stageId, ?int $index): Deal
    {
        return DB::transaction(function () use ($deal, $stageId, $index) {
            $this->placeInStage($deal, PipelineStage::findOrFail($stageId), $index);

            return $deal->fresh(['stage', 'contact:id,name', 'owner:id,name']);
        });
    }

    /** @param  string  $status  open | won | lost */
    public function setStatus(Deal $deal, string $status): Deal
    {
        if ($deal->status === $status) {
            return $deal;
        }
        $stages = PipelineStage::where('pipeline_id', $deal->pipeline_id)->where('type', $status)->orderBy('position')->get();
        $stage = $status === PipelineStage::OPEN
            ? ($stages->firstWhere('id', $deal->last_open_stage_id) ?? $stages->first())
            : $stages->first();

        return $this->move($deal, $stage->id, null);
    }

    /** Saves the deal into a stage, keeping status, closing time and column order consistent. */
    private function placeInStage(Deal $deal, PipelineStage $stage, ?int $index): void
    {
        $changed = $deal->stage_id !== $stage->id;
        $deal->pipeline_id = $stage->pipeline_id;
        if ($changed) {
            $deal->stage_id = $stage->id;
            $deal->stage_changed_at = now();
            $wasClosed = $deal->exists && $deal->status !== PipelineStage::OPEN;
            $deal->status = $stage->type;
            if ($stage->type === PipelineStage::OPEN) {
                $deal->last_open_stage_id = $stage->id;
                $deal->closed_at = null;
            } elseif (! $wasClosed || ! $deal->closed_at) {
                $deal->closed_at = now();
            }
        }
        $deal->last_activity_at = now();

        $ids = Deal::where('stage_id', $stage->id)->when($deal->exists, fn ($q) => $q->whereKeyNot($deal->id))
            ->orderBy('position')->orderBy('created_at')->lockForUpdate()->pluck('id')->all();
        $index = $index === null ? count($ids) : max(0, min($index, count($ids)));
        $deal->position = $index + 1;
        $deal->save();
        foreach (array_slice($ids, $index) as $i => $id) {
            Deal::whereKey($id)->toBase()->update(['position' => $index + $i + 2]);
        }
    }

    private function assertOwner(?string $userId): void
    {
        if ($userId && ! BusinessUser::where('business_id', Tenant::idOrFail())->where('user_id', $userId)
            ->where('is_active', true)->whereNotNull('accepted_at')->exists()) {
            throw ValidationException::withMessages(['owner_id' => 'Choose an active member of this workspace.']);
        }
    }

    public function formatDeal(Deal $d): array
    {
        $open = $d->status === PipelineStage::OPEN;
        $rotting = $open && $d->stage?->rotting_days && $d->last_activity_at
            && $d->last_activity_at->lt(now()->subDays($d->stage->rotting_days));

        return [
            'id' => $d->id,
            'pipeline_id' => $d->pipeline_id,
            'stage_id' => $d->stage_id,
            'stage_name' => $d->stage?->name,
            'stage_color' => $d->stage?->color,
            'title' => $d->title,
            'value' => (float) $d->value,
            'priority' => $d->priority,
            'status' => $d->status,
            'contact_id' => $d->contact_id,
            'contact_name' => $d->contact?->name,
            'owner_id' => $d->owner_id,
            'owner_name' => $d->owner?->name,
            'expected_close_date' => $d->expected_close_date?->format('Y-m-d'),
            'description' => $d->description,
            'is_rotting' => (bool) $rotting,
            'is_overdue' => $open && $d->expected_close_date && $d->expected_close_date->format('Y-m-d') < $this->today(),
            'stage_changed_at' => $d->stage_changed_at?->toIso8601String(),
            'last_activity_at' => $d->last_activity_at?->toIso8601String(),
            'closed_at' => $d->closed_at?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }

    /** @var array<string, string> timezone per business, so formatting a list reads it once */
    private array $timezones = [];

    private function today(): string
    {
        $businessId = Tenant::idOrFail();

        return now($this->timezones[$businessId] ??= Business::find($businessId)?->timezone ?: config('app.timezone'))->format('Y-m-d');
    }

    // ── Board and figures ────────────────────────────────────────────────────

    public function board(Pipeline $pipeline, array $filters): array
    {
        unset($filters['stage_id']);
        $filters['pipeline_id'] = $pipeline->id;
        $totals = $this->query($filters)->toBase()->selectRaw('stage_id, COUNT(*) as c, COALESCE(SUM(value), 0) as v')
            ->groupBy('stage_id')->get()->keyBy('stage_id');

        return [
            'currency' => self::currency(),
            'stages' => $pipeline->stages->map(fn (PipelineStage $s) => $this->formatStage($s) + [
                'deals_count' => (int) ($totals[$s->id]->c ?? 0),
                'total_value' => (float) ($totals[$s->id]->v ?? 0),
                'deals' => $this->query($filters)->where('stage_id', $s->id)->orderBy('position')->orderBy('created_at')
                    ->limit(self::BOARD_CARDS)->get()->map(fn (Deal $d) => $this->formatDeal($d))->all(),
            ])->values()->all(),
        ];
    }

    /** weighted_forecast = open value × stage probability; win_rate is null until a deal is closed. */
    public function stats(Pipeline $pipeline): array
    {
        $rows = Deal::where('deals.pipeline_id', $pipeline->id)->join('pipeline_stages as s', 's.id', '=', 'deals.stage_id')
            ->toBase()->selectRaw('deals.status, COUNT(*) as c, COALESCE(SUM(deals.value), 0) as v, COALESCE(SUM(deals.value * s.probability / 100.0), 0) as w')
            ->groupBy('deals.status')->get()->keyBy('status');
        $count = fn (string $s) => (int) ($rows[$s]->c ?? 0);
        $value = fn (string $s) => round((float) ($rows[$s]->v ?? 0), 2);
        $closed = $count('won') + $count('lost');

        return [
            'currency' => self::currency(),
            'open_count' => $count('open'),
            'open_value' => $value('open'),
            'weighted_forecast' => round((float) ($rows['open']->w ?? 0), 2),
            'won_count' => $count('won'),
            'won_value' => $value('won'),
            'lost_count' => $count('lost'),
            'win_rate' => $closed ? round($count('won') / $closed * 100, 1) : null,
            'average_open_value' => $count('open') ? round($value('open') / $count('open'), 2) : 0.0,
        ];
    }
}
