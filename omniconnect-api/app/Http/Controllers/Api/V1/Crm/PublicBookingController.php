<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SchedulingLink;
use App\Services\Crm\SchedulingService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * /booking/{slug}: the public booking page (no sign-in, rate limited). Answers never include
 * contact data or staff details, so a visitor can't tell whether a number is already a contact.
 */
class PublicBookingController extends Controller
{
    /** Most days of free times one request may ask for. */
    private const MAX_RANGE_DAYS = 42;

    public function __construct(private SchedulingService $scheduling) {}

    public function show(string $slug): JsonResponse
    {
        return $this->forLink($slug, fn (SchedulingLink $link, Business $business) => ApiResponse::success([
            'name' => $link->name,
            'description' => $link->description,
            'duration_minutes' => $link->duration_minutes,
            'max_days_ahead' => $link->max_days_ahead,
            'business_name' => $business->name,
            'logo_url' => $business->logo_url,
            'timezone' => $this->scheduling->businessTimezone(),
        ]));
    }

    public function slots(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'timezone' => 'nullable|string|max:64',
        ]);
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > self::MAX_RANGE_DAYS) {
            return ApiResponse::error('Choose a shorter period.', 422);
        }

        return $this->forLink($slug, function (SchedulingLink $link) use ($data) {
            $tz = Timezones::normalize((string) ($data['timezone'] ?? '')) ?? $this->scheduling->businessTimezone();

            return ApiResponse::success([
                'timezone' => $tz,
                'days' => (object) $this->scheduling->slots($link, $data['from'], $data['to'], $tz),
            ]);
        });
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'starts_at' => 'required|date',
            'name' => 'required|string|max:255',
            'country_code' => 'required|string|max:6',
            'phone' => 'required|string|max:32',
            'email' => 'nullable|email|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        return $this->forLink($slug, function (SchedulingLink $link) use ($data) {
            $appointment = $this->scheduling->bookPublic($link, $data);

            return ApiResponse::created([
                'starts_at' => $appointment->starts_at->toIso8601ZuluString(),
                'ends_at' => $appointment->ends_at->toIso8601ZuluString(),
                'service_name' => $link->name,
                'staff_name' => $appointment->staff?->name,
            ], 'Your appointment is booked.');
        });
    }

    private function forLink(string $slug, callable $callback): JsonResponse
    {
        $link = SchedulingLink::withoutGlobalScope('business')->where('slug', $slug)->where('is_active', true)->first();
        $business = $link ? Business::find($link->business_id) : null;
        if (! $business || ! $business->is_active) {
            return ApiResponse::error('This booking page isn\'t available.', 404);
        }

        return Tenant::run($business->id, fn () => $callback($link, $business));
    }
}
