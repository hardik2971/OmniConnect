<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Controller;
use App\Services\Campaigns\CampaignSimulationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/campaign-simulation — diagnostics only (port of campaign-simulation.controller). Disabled in
 * production: an endpoint that can spin 50k iterations is a denial-of-service lever there.
 */
class CampaignSimulationController extends Controller
{
    public function __construct(private CampaignSimulationService $simulations) {}

    public function index(): JsonResponse
    {
        return $this->guard() ?? ApiResponse::success($this->simulations->overview(), 'Campaign simulation fetched successfully.');
    }

    public function show(string $id): JsonResponse
    {
        if ($blocked = $this->guard()) {
            return $blocked;
        }
        $run = $this->simulations->get($id);

        return $run ? ApiResponse::success($run, 'Simulation run fetched successfully.') : ApiResponse::error('Simulation run not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        if ($blocked = $this->guard()) {
            return $blocked;
        }
        $data = $request->validate(['count' => ['required', 'integer', 'min:1', 'max:'.CampaignSimulationService::MAX_CONTACTS]]);

        return ApiResponse::success($this->simulations->start((int) $data['count']), 'Campaign simulation started successfully.');
    }

    private function guard(): ?JsonResponse
    {
        return app()->environment('production') ? ApiResponse::error('Campaign simulation is disabled in production.', 403) : null;
    }
}
