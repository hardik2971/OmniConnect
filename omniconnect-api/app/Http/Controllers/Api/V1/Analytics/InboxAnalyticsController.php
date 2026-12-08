<?php

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\InboxAnalyticsService;
use App\Services\Analytics\ReportScheduleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /analytics/inbox — team inbox analytics, CSV export and weekly report schedules. */
class InboxAnalyticsController extends Controller
{
    public function __construct(private InboxAnalyticsService $analytics, private ReportScheduleService $schedules) {}

    public static function filterRules(): array
    {
        return [
            'from_date' => ['sometimes', 'nullable', 'date'],
            'to_date' => ['sometimes', 'nullable', 'date'],
            'team_id' => ['sometimes', 'nullable', 'uuid'],
            'operator_ids' => ['sometimes', 'nullable'],
            'whatsapp_number_id' => ['sometimes', 'nullable', 'string'],
        ];
    }

    private function query(Request $request, array $extra = []): array
    {
        $request->validate(self::filterRules() + $extra);

        return $request->query();
    }

    public function filters(): JsonResponse
    {
        return ApiResponse::success($this->analytics->filters([]), 'Filter options fetched.');
    }

    public function overview(Request $request): JsonResponse
    {
        return ApiResponse::success($this->analytics->overview($this->query($request)), 'Inbox overview fetched.');
    }

    public function charts(Request $request): JsonResponse
    {
        return ApiResponse::success($this->analytics->charts($this->query($request)), 'Inbox chart data fetched.');
    }

    public function messages(Request $request): JsonResponse
    {
        return ApiResponse::success($this->analytics->messages($this->query($request)), 'Message analytics fetched.');
    }

    public function operatorPerformance(Request $request): JsonResponse
    {
        $q = $this->query($request, [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort_by' => ['sometimes', 'nullable', 'string'],
            'sort_order' => ['sometimes', 'nullable', 'in:asc,desc,ASC,DESC'],
        ]);

        return ApiResponse::success($this->analytics->operatorPerformance($q), 'Operator performance fetched.');
    }

    public function export(Request $request): Response
    {
        $q = $this->query($request, ['export_type' => ['sometimes', 'in:overview,operator_performance,ticket_level']]);
        ['csv' => $csv, 'filename' => $filename] = $this->analytics->export($q, $q['export_type'] ?? 'ticket_level');

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Filename' => $filename,
        ]);
    }

    // ── Report schedules ─────────────────────────────────────────────────────

    public function listSchedules(): JsonResponse
    {
        return ApiResponse::success($this->schedules->listWeekly('inbox'), 'Report schedules fetched.');
    }

    public function createSchedule(Request $request): JsonResponse
    {
        ReportScheduleService::normalizeDay($request);
        $data = $request->validate(ReportScheduleService::weeklyRules(true));

        return ApiResponse::created($this->schedules->createWeekly('inbox', $data, $request->user()), 'Report schedule created.');
    }

    public function updateSchedule(Request $request, string $id): JsonResponse
    {
        $schedule = ReportScheduleService::weeklyModel('inbox')::query()->findOrFail($id);
        ReportScheduleService::normalizeDay($request);
        $data = $request->validate(ReportScheduleService::weeklyRules(false));

        return ApiResponse::success($this->schedules->updateWeekly($schedule, $data), 'Report schedule updated.');
    }

    public function deleteSchedule(string $id): JsonResponse
    {
        $schedule = ReportScheduleService::weeklyModel('inbox')::query()->findOrFail($id);
        $schedule->delete();

        return ApiResponse::success(['id' => $schedule->id], 'Report schedule deleted.');
    }
}
