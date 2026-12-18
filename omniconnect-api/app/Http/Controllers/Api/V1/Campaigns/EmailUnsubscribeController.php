<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Controller;
use App\Services\Email\EmailUnsubscribe;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public: the unsubscribe link of campaign mail. GET tells the page whom the link is for; POST unsubscribes (the page's
 * button, and mail programs' one-click unsubscribe, RFC 8058, which posts "List-Unsubscribe=One-Click" to the link).
 */
class EmailUnsubscribeController extends Controller
{
    public function __construct(private EmailUnsubscribe $unsubscribe) {}

    public function show(Request $request): JsonResponse
    {
        $status = $this->unsubscribe->status(self::token($request));

        return $status ? ApiResponse::success($status) : self::invalid();
    }

    public function store(Request $request): JsonResponse
    {
        $status = $this->unsubscribe->unsubscribe(self::token($request));

        return $status ? ApiResponse::success($status, 'Unsubscribed') : self::invalid();
    }

    private static function token(Request $request): string
    {
        $token = $request->query('token', $request->input('token'));

        return is_string($token) ? mb_substr($token, 0, 200) : '';
    }

    private static function invalid(): JsonResponse
    {
        return ApiResponse::error('This unsubscribe link is not valid. It may have been copied only in part.', 404);
    }
}
