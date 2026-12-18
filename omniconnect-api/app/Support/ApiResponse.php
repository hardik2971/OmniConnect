<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/**
 * The single response envelope used by every endpoint:
 * { success, message, data } and, for lists, { success, message, data, pagination }.
 */
class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }

    public static function created(mixed $data = null, string $message = 'Created'): JsonResponse
    {
        return self::success($data, $message, 201);
    }

    /** @param  array  $meta  more pagination fields (e.g. next_cursor) */
    public static function paginated(LengthAwarePaginator $paginator, string $message = 'OK', ?callable $map = null, array $meta = []): JsonResponse
    {
        $items = collect($paginator->items());

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $map ? $items->map($map)->values() : $items->values(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'total_pages' => $paginator->lastPage(),
            ] + $meta,
        ]);
    }

    public static function error(string $message, int $status = 400, array $extra = []): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message] + $extra, $status);
    }
}
