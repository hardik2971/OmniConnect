<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Services\Crm\PipelineService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/** /pipelines and /pipeline-stages */
class PipelineController extends Controller
{
    public function __construct(private PipelineService $pipelines) {}

    public function index(): JsonResponse
    {
        $this->pipelines->ensureDefault();

        return ApiResponse::success(Pipeline::with('stages')->withCount('deals')->orderBy('position')->get()
            ->map(fn (Pipeline $p) => $this->pipelines->formatPipeline($p))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100', $this->uniqueName()]]);
        $pipeline = $this->pipelines->createPipeline($data['name'], ! Pipeline::query()->exists());

        return ApiResponse::created($this->pipelines->formatPipeline($pipeline));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', $this->uniqueName()->ignore($pipeline->id)],
            'is_default' => ['sometimes', 'accepted'],
        ]);
        if (isset($data['name'])) {
            $pipeline->update(['name' => $data['name']]);
        }
        if (! empty($data['is_default'])) {
            $this->pipelines->makeDefault($pipeline);
        }

        return ApiResponse::success($this->pipelines->formatPipeline($pipeline->fresh()), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        $this->pipelines->deletePipeline(Pipeline::findOrFail($id));

        return ApiResponse::success(null, 'Deleted');
    }

    public function board(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->pipelines->board(Pipeline::with('stages')->findOrFail($id), $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(Deal::STATUSES)],
            'priority' => ['nullable', Rule::in(Deal::PRIORITIES)],
            'owner_id' => 'nullable|string|max:36',
        ])));
    }

    public function stats(string $id): JsonResponse
    {
        return ApiResponse::success($this->pipelines->stats(Pipeline::findOrFail($id)));
    }

    public function storeStage(Request $request, string $id): JsonResponse
    {
        $stage = $this->pipelines->createStage(Pipeline::findOrFail($id), $request->validate($this->stageRules(true)));

        return ApiResponse::created($this->pipelines->formatStage($stage));
    }

    public function reorderStages(Request $request, string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $data = $request->validate(['stage_ids' => 'required|array|max:100', 'stage_ids.*' => 'uuid|distinct']);
        $this->pipelines->reorderStages($pipeline, $data['stage_ids']);

        return ApiResponse::success($this->pipelines->formatPipeline($pipeline->fresh()), 'Stages reordered');
    }

    public function updateStage(Request $request, string $id): JsonResponse
    {
        $stage = $this->pipelines->updateStage(PipelineStage::findOrFail($id), $request->validate($this->stageRules(false)));

        return ApiResponse::success($this->pipelines->formatStage($stage), 'Updated');
    }

    public function destroyStage(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['move_to' => 'nullable|uuid']);
        $this->pipelines->deleteStage(PipelineStage::findOrFail($id), $data['move_to'] ?? null);

        return ApiResponse::success(null, 'Deleted');
    }

    private function uniqueName(): Unique
    {
        return Rule::unique('pipelines', 'name')->where('business_id', Tenant::idOrFail());
    }

    private function stageRules(bool $create): array
    {
        return [
            'name' => $create ? ['required', 'string', 'max:100'] : ['sometimes', 'required', 'string', 'max:100'],
            'color' => ['sometimes', Rule::in(PipelineService::COLORS)],
            'probability' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'rotting_days' => ['sometimes', 'nullable', 'integer', 'between:1,365'],
        ];
    }
}
