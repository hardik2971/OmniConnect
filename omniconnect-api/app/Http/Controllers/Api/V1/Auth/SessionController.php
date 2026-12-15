<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** /auth/sessions: the devices the signed-in user is signed in on. */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()->getKey();
        $tokens = $request->user()->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get();
        $businesses = Business::whereIn('id', $tokens->pluck('business_id')->filter()->unique())->pluck('name', 'id');

        return ApiResponse::success($tokens
            ->sortByDesc(fn (PersonalAccessToken $t) => [$t->getKey() === $current, (string) ($t->last_used_at ?? $t->created_at)])
            ->map(fn (PersonalAccessToken $t) => [
                'id' => $t->getKey(),
                'is_current' => $t->getKey() === $current,
                ...self::device((string) $t->user_agent),
                'ip_address' => $t->ip_address,
                'business_name' => $businesses[$t->business_id] ?? null,
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'created_at' => $t->created_at?->toIso8601String(),
            ])->values()->all());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($id === $request->user()->currentAccessToken()->getKey()) {
            return ApiResponse::error('This is the device you\'re using. Use Sign out instead.', 422);
        }
        $request->user()->tokens()->findOrFail($id)->delete();

        return ApiResponse::success(null, 'Signed out');
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $count = $request->user()->tokens()->where('id', '!=', $request->user()->currentAccessToken()->getKey())->delete();

        return ApiResponse::success(['revoked' => $count], 'Other devices signed out');
    }

    /** @return array{browser: ?string, os: ?string} best guess from the user agent */
    public static function device(string $agent): array
    {
        $match = function (array $patterns) use ($agent): ?string {
            foreach ($patterns as $pattern => $name) {
                if (preg_match($pattern, $agent)) {
                    return $name;
                }
            }

            return null;
        };

        return [
            'browser' => $match(['/Edg/' => 'Edge', '/OPR\//' => 'Opera', '/Firefox|FxiOS/' => 'Firefox', '/Chrome|CriOS/' => 'Chrome', '/Safari/' => 'Safari', '/okhttp|Dart|Expo|CFNetwork/i' => 'Mobile app']),
            'os' => $match(['/Windows/' => 'Windows', '/iPhone|iPad/' => 'iOS', '/Android/' => 'Android', '/Mac OS X|Macintosh/' => 'macOS', '/CrOS/' => 'ChromeOS', '/Linux/' => 'Linux']),
        ];
    }
}
