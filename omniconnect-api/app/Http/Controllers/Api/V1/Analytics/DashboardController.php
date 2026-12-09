<?php

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\DashboardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /dashboard — home overview cards. `range` (7d|30d|90d, or 7|30|90) sets the message-volume window. */
class DashboardController extends Controller
{
    public function overview(Request $request, DashboardService $dashboard): JsonResponse
    {
        $data = $request->validate(['range' => 'nullable|string|in:7d,30d,90d,7,30,90']);

        return ApiResponse::success($dashboard->overview($data['range'] ?? null), 'Dashboard overview fetched.');
    }
}
