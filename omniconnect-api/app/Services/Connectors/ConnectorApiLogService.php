<?php

namespace App\Services\Connectors;

use App\Models\ConnectorApiLog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/** Audit log of public connector API calls (never stores the token or Authorization header). */
class ConnectorApiLogService
{
    public function sanitize(ConnectorApiLog $log): array
    {
        return [
            'id' => $log->id,
            'connector_api_token_id' => $log->connector_api_token_id,
            'method' => $log->method,
            'endpoint' => $log->endpoint,
            'status_code' => $log->status_code,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'response_time_ms' => $log->response_time_ms,
            'error_message' => $log->error_message,
            'request_body' => $log->request_body,
            'response_summary' => $log->response_summary,
            'created_at' => $log->created_at,
        ];
    }

    /** Tenant logs, newest first. Filters: status_code, method, endpoint, token_id, from_date, to_date. */
    public function paginate(array $q): LengthAwarePaginator
    {
        $query = ConnectorApiLog::query();
        if (isset($q['status_code']) && $q['status_code'] !== '' && is_numeric($q['status_code'])) {
            $query->where('status_code', (int) $q['status_code']);
        }
        // UI filter: status=success|error (2xx-3xx vs 4xx-5xx) or a numeric status code.
        $status = strtolower((string) ($q['status'] ?? ''));
        if (is_numeric($status)) {
            $query->where('status_code', (int) $status);
        } elseif (in_array($status, ['success', 'succeeded', 'ok'], true)) {
            $query->where('status_code', '<', 400);
        } elseif (in_array($status, ['error', 'failed', 'failure'], true)) {
            $query->where('status_code', '>=', 400);
        }
        if (! empty($q['method'])) {
            $query->where('method', strtoupper((string) $q['method']));
        }
        if (! empty($q['endpoint'])) {
            $query->where('endpoint', 'like', '%'.$q['endpoint'].'%');
        }
        // Free-text search from the dashboard table matches the request path.
        if (! empty($q['search']) && is_string($q['search'])) {
            $query->where('endpoint', 'like', '%'.addcslashes($q['search'], '%_\\').'%');
        }
        if (! empty($q['token_id'])) {
            $query->where('connector_api_token_id', (string) $q['token_id']);
        }
        foreach (['from_date' => '>=', 'to_date' => '<='] as $key => $op) {
            if (! empty($q[$key]) && strtotime((string) $q[$key]) !== false) {
                $query->where('created_at', $op, Carbon::parse($q[$key]));
            }
        }
        $perPage = min(max((int) ($q['per_page'] ?? $q['limit'] ?? 20), 1), 100);

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    /** @return array{days:int, total:int, success_rate:?float, average_ms:?int, by_class:array{2xx:int, 3xx:int, 4xx:int, 5xx:int}} */
    public function stats(int $days, ?string $tokenId): array
    {
        $rows = ConnectorApiLog::query()->where('created_at', '>=', now()->subDays($days))
            ->when($tokenId, fn ($q) => $q->where('connector_api_token_id', $tokenId))
            ->toBase()->selectRaw('status_code, COUNT(*) as c, SUM(response_time_ms) as ms, COUNT(response_time_ms) as timed')->groupBy('status_code')->get();
        $total = (int) $rows->sum('c');
        $timed = (int) $rows->sum('timed');
        $class = fn (int $n) => (int) $rows->filter(fn ($r) => intdiv((int) $r->status_code, 100) === $n)->sum('c');

        return [
            'days' => $days,
            'total' => $total,
            'success_rate' => $total ? round($class(2) / $total * 100, 1) : null,
            'average_ms' => $timed ? (int) round($rows->sum('ms') / $timed) : null,
            'by_class' => ['2xx' => $class(2), '3xx' => $class(3), '4xx' => $class(4), '5xx' => $class(5)],
        ];
    }

    /** Writes one log row; caps every client-controlled string to its column width. */
    public function create(array $d): void
    {
        $cap = fn (?string $v, int $max) => $v === null ? null : mb_substr($v, 0, $max);
        $log = new ConnectorApiLog([
            'connector_api_token_id' => $d['token_id'] ?? null,
            'method' => $cap($d['method'] ?? null, 10),
            'endpoint' => $cap($d['endpoint'] ?? null, 512),
            'status_code' => $d['status_code'] ?? null,
            'ip_address' => $cap($d['ip_address'] ?? null, 64),
            'user_agent' => $cap($d['user_agent'] ?? null, 512),
            'response_time_ms' => $d['response_time_ms'] ?? null,
            'error_message' => $d['error_message'] ?? null,
            'request_body' => $d['request_body'] ?? null,
            'response_summary' => $d['response_summary'] ?? null,
        ]);
        $log->business_id = $d['business_id'];
        $log->save();
    }
}
