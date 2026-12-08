<?php

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Models\AccountReportSchedule;
use App\Services\Analytics\ReportScheduleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /account-report-schedules — Settings → Send report schedule (daily / weekly / monthly account report). */
class AccountReportScheduleController extends Controller
{
    public function __construct(private ReportScheduleService $schedules) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success($this->schedules->listAccount(), 'Report schedules fetched successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        ReportScheduleService::normalizeDay($request);
        $data = $request->validate(ReportScheduleService::accountRules(true));

        return ApiResponse::created($this->schedules->createAccount($data, $request->user()), 'Report schedule created successfully.');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $schedule = AccountReportSchedule::query()->findOrFail($id);
        ReportScheduleService::normalizeDay($request);
        $data = $request->validate(ReportScheduleService::accountRules(false));

        return ApiResponse::success($this->schedules->updateAccount($schedule, $data)->fresh(), 'Report schedule updated successfully.');
    }

    public function destroy(string $id): JsonResponse
    {
        $schedule = AccountReportSchedule::query()->findOrFail($id);
        $schedule->delete();

        return ApiResponse::success(['id' => $schedule->id], 'Report schedule deleted successfully.');
    }
}
