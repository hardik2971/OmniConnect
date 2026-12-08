<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleSheetsService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Connectors → Google: OAuth connection + Sheets read/write. */
class GoogleSheetsController extends Controller
{
    public function __construct(private GoogleSheetsService $google) {}

    private function run(callable $fn, string $message): JsonResponse
    {
        try {
            return ApiResponse::success($fn(), $message);
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
    }

    public function connect(): JsonResponse
    {
        return $this->run(fn () => ['url' => $this->google->buildAuthUrl(Tenant::idOrFail())], 'Authorization URL generated.');
    }

    public function callback(Request $request): RedirectResponse
    {
        $base = rtrim((string) config('services.frontend_url'), '/').'/connectors/integrations';
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        if ($request->filled('error') || $code === '' || $state === '') {
            return redirect()->away($base.'?google=error');
        }
        try {
            $this->google->handleCallback($code, $state);

            return redirect()->away($base.'?google=connected');
        } catch (\Throwable $e) {
            Log::error('Google Sheets OAuth callback failed.', ['error' => $e->getMessage()]);

            return redirect()->away($base.'?google=error');
        }
    }

    public function status(): JsonResponse
    {
        return ApiResponse::success($this->google->status(Tenant::idOrFail()), 'Google connection status retrieved.');
    }

    public function accessToken(): JsonResponse
    {
        return $this->run(fn () => ['access_token' => $this->google->accessToken(Tenant::idOrFail())], 'Access token issued.');
    }

    public function disconnect(): JsonResponse
    {
        $this->google->disconnect(Tenant::idOrFail());

        return ApiResponse::success(null, 'Google account disconnected.');
    }

    public function metadata(Request $request): JsonResponse
    {
        $data = $request->validate(['spreadsheet' => ['required', 'string', 'max:2048']]);

        return $this->run(fn () => $this->google->metadata(Tenant::idOrFail(), $data['spreadsheet']), 'Spreadsheet retrieved.');
    }

    public function read(Request $request): JsonResponse
    {
        $data = $request->validate(['spreadsheet' => ['required', 'string', 'max:2048'], 'range' => ['required', 'string', 'max:255']]);

        return $this->run(fn () => $this->google->read(Tenant::idOrFail(), $data['spreadsheet'], $data['range']), 'Values read.');
    }

    public function append(Request $request): JsonResponse
    {
        $data = $request->validate([
            'spreadsheet' => ['required', 'string', 'max:2048'], 'range' => ['required', 'string', 'max:255'],
            'values' => ['present', 'array'], 'values.*' => ['array'],
            'headers' => ['nullable', 'array'], 'headers.*' => ['nullable', 'string'],
        ]);

        return $this->run(fn () => $this->google->append(Tenant::idOrFail(), $data['spreadsheet'], $data['range'],
            $data['values'], $data['headers'] ?? null), 'Rows appended.');
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'spreadsheet' => ['required', 'string', 'max:2048'], 'range' => ['required', 'string', 'max:255'],
            'values' => ['present', 'array'], 'values.*' => ['array'],
        ]);

        return $this->run(fn () => $this->google->update(Tenant::idOrFail(), $data['spreadsheet'], $data['range'], $data['values']), 'Values updated.');
    }
}
