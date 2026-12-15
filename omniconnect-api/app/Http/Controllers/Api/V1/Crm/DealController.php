<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Services\Crm\PipelineService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/** /deals */
class DealController extends Controller
{
    public function __construct(private PipelineService $pipelines) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'pipeline_id' => 'nullable|uuid',
            'stage_id' => 'nullable|uuid',
            'contact_id' => 'nullable|uuid',
            'owner_id' => 'nullable|string|max:36',
            'status' => ['nullable', Rule::in(Deal::STATUSES)],
            'priority' => ['nullable', Rule::in(Deal::PRIORITIES)],
            'search' => 'nullable|string|max:100',
            'sort' => 'nullable|in:title,value,expected_close_date,created_at,last_activity_at',
            'order' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $page = $this->pipelines->query($f)->orderBy('deals.'.($f['sort'] ?? 'created_at'), $f['order'] ?? 'desc')
            ->paginate((int) ($f['per_page'] ?? 20));

        return ApiResponse::paginated($page, 'OK', fn (Deal $d) => $this->pipelines->formatDeal($d));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->pipelines->formatDeal(Deal::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $data['value'] ??= 0;

        return ApiResponse::created($this->pipelines->formatDeal($this->pipelines->createDeal($data, $request->user())));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $deal = Deal::findOrFail($id);
        $data = $request->validate($this->rules(false));
        if (array_key_exists('value', $data)) {
            $data['value'] ??= 0;
        }

        return ApiResponse::success($this->pipelines->formatDeal($this->pipelines->updateDeal($deal, $data)), 'Updated');
    }

    /** `index` is the zero-based place in the column; without it the deal goes last. */
    public function move(Request $request, string $id): JsonResponse
    {
        $deal = Deal::findOrFail($id);
        $data = $request->validate([
            'stage_id' => ['required', 'uuid', $this->inBusiness('pipeline_stages')],
            'index' => 'nullable|integer|min:0',
        ]);

        return ApiResponse::success($this->pipelines->formatDeal($this->pipelines->move($deal, $data['stage_id'], $data['index'] ?? null)), 'Moved');
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $deal = Deal::findOrFail($id);
        $data = $request->validate(['status' => ['required', Rule::in(Deal::STATUSES)]]);

        return ApiResponse::success($this->pipelines->formatDeal($this->pipelines->setStatus($deal, $data['status'])), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        Deal::findOrFail($id)->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    private function inBusiness(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('business_id', Tenant::idOrFail());
    }

    private function rules(bool $create): array
    {
        $req = $create ? ['required'] : ['sometimes', 'required'];

        return [
            'title' => [...$req, 'string', 'max:255'],
            'stage_id' => [...$req, 'uuid', $this->inBusiness('pipeline_stages')],
            'value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'priority' => ['sometimes', 'required', Rule::in(Deal::PRIORITIES)],
            'owner_id' => ['sometimes', 'nullable', 'uuid'],
            'contact_id' => ['sometimes', 'nullable', 'uuid', $this->inBusiness('contacts')],
            'expected_close_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
