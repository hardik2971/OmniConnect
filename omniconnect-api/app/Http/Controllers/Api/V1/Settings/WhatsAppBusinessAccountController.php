<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\WhatsApp\WabaService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /settings/whatsapp-business-account — the business's WhatsApp channel. */
class WhatsAppBusinessAccountController extends Controller
{
    public function __construct(private WabaService $waba) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->waba->format($this->business()));
    }

    public function channelStatus(Request $request): JsonResponse
    {
        return ApiResponse::success($this->waba->channelStatus($this->business(), ! $request->boolean('cached')));
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'waba_id' => 'required|string|max:64|regex:/^\d+$/',
            'phone_number_id' => 'required|string|max:64|regex:/^\d+$/',
            'access_token' => 'required|string|max:1024',
        ]);
        $b = $this->waba->connectManual($this->business(), $data['waba_id'], $data['phone_number_id'], $data['access_token']);

        return ApiResponse::success($this->waba->format($b), 'WhatsApp connected');
    }

    public function embeddedSignup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:2048',
            'waba_id' => 'nullable|string|max:64|regex:/^\d+$/',
            'phone_number_id' => 'nullable|string|max:64|regex:/^\d+$/',
            'pin' => 'nullable|digits:6',
        ]);
        $b = $this->waba->embeddedSignup($this->business(), $data['code'], $data['waba_id'] ?? null, $data['phone_number_id'] ?? null, $data['pin'] ?? null);

        return ApiResponse::success($this->waba->format($b), 'WhatsApp connected');
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'about' => 'sometimes|nullable|string|max:139',
            'address' => 'sometimes|nullable|string|max:256',
            'description' => 'sometimes|nullable|string|max:512',
            'email' => 'sometimes|nullable|email|max:128',
            'websites' => 'sometimes|array|max:2',
            'websites.*' => 'url|max:256',
            'vertical' => ['sometimes', 'nullable', Rule::in(WabaService::VERTICALS)],
        ]);
        // A blank industry means "leave it as is" (Meta rejects an empty vertical); other blanks clear the field.
        if (array_key_exists('vertical', $data) && ($data['vertical'] === null || $data['vertical'] === '')) {
            unset($data['vertical']);
        }
        $b = $this->waba->updateProfile($this->business(), array_map(fn ($v) => $v ?? '', $data));

        return ApiResponse::success($this->waba->format($b), 'Profile updated');
    }

    public function syncAppData(): JsonResponse
    {
        $b = $this->business();
        $status = $this->waba->channelStatus($b);
        $this->waba->syncProfile($b->fresh());

        return ApiResponse::success(['account' => $this->waba->format($b->fresh()), 'status' => $status], 'WhatsApp data synced');
    }

    public function syncProfile(): JsonResponse
    {
        return ApiResponse::success($this->waba->format($this->waba->syncProfile($this->business())), 'Profile synced');
    }

    public function uploadPicture(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|image|mimes:jpg,jpeg,png|max:5120|dimensions:min_width=192,min_height=192']);
        $b = $this->waba->uploadProfilePicture($this->business(), $request->file('file'));

        return ApiResponse::success(['url' => $b->logo_url] + ($this->waba->format($b) ?? []), 'Profile picture updated');
    }

    public function syncPicture(): JsonResponse
    {
        $b = $this->waba->syncProfilePicture($this->business());

        return ApiResponse::success(['url' => $b->logo_url, 'error' => $b->logo_sync_error], $b->logo_sync_error ?: 'Profile picture synced');
    }

    public function removePicture(): JsonResponse
    {
        $this->waba->removeProfilePicture($this->business());

        return ApiResponse::success(null, 'Profile picture removed');
    }

    public function disconnect(): JsonResponse
    {
        $this->waba->disconnect($this->business());

        return ApiResponse::success(null, 'WhatsApp disconnected');
    }

    public function catalog(): JsonResponse
    {
        return ApiResponse::success($this->waba->catalog($this->business()));
    }

    public function connectCatalog(Request $request): JsonResponse
    {
        $data = $request->validate(['catalog_id' => 'required|string|max:64|regex:/^\d+$/']);

        return ApiResponse::success($this->waba->connectCatalog($this->business(), $data['catalog_id']), 'Catalog connected');
    }

    public function disconnectCatalog(): JsonResponse
    {
        return ApiResponse::success($this->waba->disconnectCatalog($this->business()), 'Catalog disconnected');
    }

    public function catalogProducts(Request $request): JsonResponse
    {
        $data = $request->validate(['after' => 'nullable|string|max:255', 'limit' => 'nullable|integer|min:1|max:100']);

        return ApiResponse::success($this->waba->catalogProducts($this->business(), $data['after'] ?? null, (int) ($data['limit'] ?? 25)));
    }

    public function catalogSets(): JsonResponse
    {
        return ApiResponse::success($this->waba->catalogSets($this->business()));
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }
}
