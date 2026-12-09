<?php

namespace App\Http\Controllers\Api\V1\Sequences;

use App\Http\Controllers\Controller;
use App\Services\Campaigns\CampaignException;
use App\Services\Sequences\SequenceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/sequences — rule-triggered follow-up sequences (port of sequence.controller). */
class SequenceController extends Controller
{
    public function __construct(private SequenceService $sequences) {}

    public function names(): JsonResponse
    {
        return ApiResponse::success($this->sequences->names(), 'Sequence names fetched successfully.');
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

        return ApiResponse::paginated($this->sequences->paginate($filters, (int) ($filters['per_page'] ?? 20)), 'Sequences fetched successfully.');
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->sequences->transform($this->sequences->find($id)), 'Sequence fetched successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(SequenceService::rules(true));

        return $this->attempt(fn () => ApiResponse::created(
            $this->sequences->transform($this->sequences->create($data, $request->user())),
            'Sequence created successfully.'
        ));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $sequence = $this->sequences->find($id);
        $data = $request->validate(SequenceService::rules(false));

        return $this->attempt(fn () => ApiResponse::success(
            $this->sequences->transform($this->sequences->update($sequence, $data)),
            'Sequence updated successfully.'
        ));
    }

    /** POST /sequences/{id}/enroll { contact_ids: uuid[] } — start the sequence for these contacts now. */
    public function enroll(Request $request, string $id): JsonResponse
    {
        $sequence = $this->sequences->find($id);
        $data = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1', 'max:500'],
            'contact_ids.*' => ['required', 'uuid'],
        ]);

        return $this->attempt(function () use ($sequence, $data) {
            $result = $this->sequences->enroll($sequence, $data['contact_ids']);
            $n = $result['enrolled'];

            return ApiResponse::success($result, $n === 1 ? '1 contact enrolled.' : "{$n} contacts enrolled.");
        });
    }

    public function destroy(string $id): JsonResponse
    {
        $this->sequences->delete($this->sequences->find($id));

        return ApiResponse::success(['id' => $id], 'Sequence deleted successfully.');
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
