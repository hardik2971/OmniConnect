<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /public/analytics/* — scope analytics:read. Delegates to the analytics module (current tenant). */
class PublicAnalyticsController extends PublicApiController
{
    private const INBOX = 'App\\Services\\Analytics\\InboxAnalyticsService';

    private const CALLS = 'App\\Services\\Analytics\\WhatsAppCallsAnalyticsService';

    private function call(string $service, string $method, Request $request, string $message): JsonResponse
    {
        if (! class_exists($service)) {
            return ApiResponse::error('Analytics are not available on this server.', 501);
        }

        return ApiResponse::success(app($service)->{$method}($request->query()), $message);
    }

    public function inboxFilters(Request $r): JsonResponse
    {
        return $this->call(self::INBOX, 'filters', $r, 'Filter options fetched.');
    }

    public function inboxOverview(Request $r): JsonResponse
    {
        return $this->call(self::INBOX, 'overview', $r, 'Inbox overview fetched.');
    }

    public function inboxCharts(Request $r): JsonResponse
    {
        return $this->call(self::INBOX, 'charts', $r, 'Inbox chart data fetched.');
    }

    public function inboxMessages(Request $r): JsonResponse
    {
        return $this->call(self::INBOX, 'messages', $r, 'Message analytics fetched.');
    }

    public function inboxOperatorPerformance(Request $r): JsonResponse
    {
        return $this->call(self::INBOX, 'operatorPerformance', $r, 'Operator performance fetched.');
    }

    public function callsFilters(Request $r): JsonResponse
    {
        return $this->call(self::CALLS, 'filters', $r, 'Filter options fetched.');
    }

    public function callsOverview(Request $r): JsonResponse
    {
        return $this->call(self::CALLS, 'overview', $r, 'Calls overview fetched.');
    }

    public function callsCharts(Request $r): JsonResponse
    {
        return $this->call(self::CALLS, 'charts', $r, 'Calls chart data fetched.');
    }

    public function callsAgentPerformance(Request $r): JsonResponse
    {
        return $this->call(self::CALLS, 'agentPerformance', $r, 'Agent performance fetched.');
    }
}
