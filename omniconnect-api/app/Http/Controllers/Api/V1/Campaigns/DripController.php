<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Controller;
use App\Services\Campaigns\CampaignException;
use App\Services\Campaigns\DripService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/drips — reusable drip templates (port of drip.controller). */
class DripController extends Controller
{
    public function __construct(private DripService $drips) {}

    public function names(): JsonResponse
    {
        return ApiResponse::success($this->drips->names(), 'Drip names fetched successfully.');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort' => ['sometimes', 'nullable', 'string', 'max:64'],
            'order' => ['sometimes', 'nullable', 'in:asc,desc'],
            'is_active' => ['sometimes', 'nullable', 'in:true,false,1,0'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return ApiResponse::paginated($this->drips->paginate($filters, (int) ($filters['per_page'] ?? 20)), 'Drips fetched successfully.');
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->drips->find($id), 'Drip fetched successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(DripService::rules(true));

        return $this->attempt(fn () => ApiResponse::created($this->drips->create($data, $request->user()), 'Drip created successfully.'));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $drip = $this->drips->find($id);
        $data = $request->validate(DripService::rules(false));

        return $this->attempt(fn () => ApiResponse::success($this->drips->update($drip, $data), 'Drip updated successfully.'));
    }

    public function destroy(string $id): JsonResponse
    {
        $drip = $this->drips->find($id);
        $this->drips->delete($drip);

        return ApiResponse::success(['id' => $id], 'Drip deleted successfully.');
    }

    private function attempt(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (CampaignException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
    }
}
