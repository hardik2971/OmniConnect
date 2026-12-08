<?php

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\WhatsAppCallsAnalyticsService;
use App\Services\Analytics\ReportScheduleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /analytics/whatsapp-calls — WhatsApp calling analytics, CSV export and weekly report schedules. */
class WhatsAppCallsAnalyticsController extends Controller
{
    public function __construct(private WhatsAppCallsAnalyticsService $analytics, private ReportScheduleService $schedules) {}

    public static function filterRules(): array
    {
        return [
            'from_date' => ['sometimes', 'nullable', 'date'],
            'to_date' => ['sometimes', 'nullable', 'date'],
            'agent_ids' => ['sometimes', 'nullable'],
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
        return ApiResponse::success($this->analytics->overview($this->query($request)), 'WhatsApp calls overview fetched.');
    }

    public function charts(Request $request): JsonResponse
    {
        return ApiResponse::success($this->analytics->charts($this->query($request)), 'WhatsApp calls chart data fetched.');
    }

    public function agentPerformance(Request $request): JsonResponse
    {
        $q = $this->query($request, [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort_by' => ['sometimes', 'nullable', 'string'],
            'sort_order' => ['sometimes', 'nullable', 'in:asc,desc,ASC,DESC'],
        ]);

        return ApiResponse::success($this->analytics->agentPerformance($q), 'Agent call performance fetched.');
    }

    public function export(Request $request): Response
    {
        $q = $this->query($request, ['export_type' => ['sometimes', 'in:overview,agent_performance,call_level']]);
        ['csv' => $csv, 'filename' => $filename] = $this->analytics->export($q, $q['export_type'] ?? 'call_level');

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Filename' => $filename,
        ]);
    }

    // ── Report schedules ─────────────────────────────────────────────────────

    public function listSchedules(): JsonResponse
    {
        return ApiResponse::success($this->schedules->listWeekly('calls'), 'Report schedules fetched.');
    }

    public function createSchedule(Request $request): JsonResponse
    {
        ReportScheduleService::normalizeDay($request);
        $data = $request->validate(ReportScheduleService::weeklyRules(true));

        return ApiResponse::created($this->schedules->createWeekly('calls', $data, $request->user()), 'Report schedule created.');
    }

    public function updateSchedule(Request $request, string $id): JsonResponse
    {
        $schedule = ReportScheduleService::weeklyModel('calls')::query()->findOrFail($id);
        ReportScheduleService::normalizeDay($request);
        $data = $request->validate(ReportScheduleService::weeklyRules(false));

        return ApiResponse::success($this->schedules->updateWeekly($schedule, $data), 'Report schedule updated.');
    }

    public function deleteSchedule(string $id): JsonResponse
    {
        $schedule = ReportScheduleService::weeklyModel('calls')::query()->findOrFail($id);
        $schedule->delete();

        return ApiResponse::success(['id' => $schedule->id], 'Report schedule deleted.');
    }
}
