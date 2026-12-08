<?php

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\DashboardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/** /dashboard — home overview cards. */
class DashboardController extends Controller
{
    public function overview(DashboardService $dashboard): JsonResponse
    {
        return ApiResponse::success($dashboard->overview(), 'Dashboard overview fetched.');
    }
}
