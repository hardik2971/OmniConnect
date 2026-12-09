<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Services\Inbox\BusinessHoursService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /business-hours — working hours + away message. */
class BusinessHoursController extends Controller
{
    public function __construct(private BusinessHoursService $hours) {}

    public function show(): JsonResponse
    {
        $data = $this->hours->get(Tenant::idOrFail());
        $data['is_open_now'] = $this->hours->isWithinWorkingHours($data);

        return ApiResponse::success($data);
    }

    public function update(Request $request): JsonResponse
    {
        // Browsers report legacy IANA links (Asia/Calcutta); accept them and store the canonical name.
        $data = $request->validate([
            'timezone' => ['required', 'string', 'max:64', Timezones::rule()],
            'enabled' => 'nullable|boolean',
            'days' => 'required|array|min:1|max:7',
            'days.*.day' => ['required', Rule::in(BusinessHoursService::DAYS)],
            'days.*.enabled' => 'required|boolean',
            'days.*.start' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'days.*.end' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'away_message' => 'nullable|string|max:1024',
        ]);
        $data['timezone'] = Timezones::normalize($data['timezone']);
        $saved = $this->hours->save(Tenant::idOrFail(), $data);
        $saved['is_open_now'] = $this->hours->isWithinWorkingHours($saved);

        return ApiResponse::success($saved, 'Business hours saved');
    }
}
