<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Controller;
use App\Services\Campaigns\TrackedLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * GET /api/v1/r/{code} — public click-tracking redirect. Records the click (humans only) and 302s to
 * the real destination; unknown codes fall back to the app so a stale link never dead-ends.
 */
class TrackedLinkRedirectController extends Controller
{
    public function __invoke(Request $request, string $code, TrackedLinkService $links): RedirectResponse
    {
        $fallback = (string) (config('services.frontend_url') ?: config('app.url'));
        try {
            $destination = $links->resolveClick($code, $request->userAgent(), $request->ip());
        } catch (\Throwable $e) {
            Log::error('[tracked-link] redirect lookup failed', ['code' => $code, 'error' => $e->getMessage()]);
            $destination = null;
        }

        return redirect()->away($destination ?: $fallback, 302);
    }
}
