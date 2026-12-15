<?php

namespace App\Services\Connectors;

use App\Models\GoogleConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Google OAuth (Sheets + Picker) and the Sheets v4 REST read/write layer. */
class GoogleSheetsService
{
    public const SCOPES = [
        'https://www.googleapis.com/auth/spreadsheets',
        'https://www.googleapis.com/auth/drive.file',
        'https://www.googleapis.com/auth/userinfo.email',
    ];

    public const STATE_PURPOSE = 'google_sheets';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const USERINFO_URL = 'https://www.googleapis.com/oauth2/v2/userinfo';

    private const SHEETS_URL = 'https://sheets.googleapis.com/v4/spreadsheets';

    public static function isConfigured(): bool
    {
        return (bool) (config('services.google.client_id') && config('services.google.client_secret'));
    }

    public static function redirectUri(): string
    {
        return (string) (config('services.google.redirect_uri') ?: url('/api/v1/connectors/google/callback'));
    }

    private function assertConfigured(): void
    {
        if (! self::isConfigured()) {
            throw new ConnectorException('Google is not configured on the server.', 501);
        }
    }

    public function buildAuthUrl(string $businessId): string
    {
        $this->assertConfigured();

        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'access_type' => 'offline',      // refresh_token
            'prompt' => 'consent',           // force a refresh_token every time
            'include_granted_scopes' => 'true',
            'scope' => implode(' ', self::SCOPES),
            'state' => OAuthState::make($businessId, self::STATE_PURPOSE),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function handleCallback(string $code, string $state): string
    {
        $businessId = OAuthState::verify($state, self::STATE_PURPOSE);
        if (! $businessId) {
            throw new ConnectorException('Invalid or expired authorization state.');
        }
        $this->assertConfigured();

        $res = Http::asForm()->timeout(15)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        $tokens = $res->json() ?? [];
        if (! $res->successful() || empty($tokens['access_token'])) {
            throw new ConnectorException('Google token exchange failed ('.$res->status().'): '.($tokens['error_description'] ?? $tokens['error'] ?? 'unknown error'));
        }

        $email = null;
        try {
            $email = Http::withToken($tokens['access_token'])->timeout(10)->get(self::USERINFO_URL)->json('email');
        } catch (\Throwable $e) {
            Log::warning('[GoogleSheets] Could not fetch userinfo email', ['error' => $e->getMessage()]);
        }

        $conn = GoogleConnection::withoutGlobalScope('business')->firstOrNew(['business_id' => $businessId]);
        $conn->business_id = $businessId;
        $conn->fill([
            'google_email' => $email,
            'access_token_encrypted' => $tokens['access_token'],
            'expiry_date' => isset($tokens['expires_in']) ? now()->addSeconds((int) $tokens['expires_in']) : null,
            'scope' => $tokens['scope'] ?? implode(' ', self::SCOPES),
        ]);
        if (! empty($tokens['refresh_token'])) {
            $conn->refresh_token_encrypted = $tokens['refresh_token'];
        }
        $conn->save();

        return $businessId;
    }

    public function status(string $businessId): array
    {
        $conn = GoogleConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $conn) {
            return ['connected' => false, 'configured' => self::isConfigured()];
        }

        return ['connected' => true, 'configured' => self::isConfigured(), 'email' => $conn->google_email,
            'scope' => $conn->scope, 'connected_at' => $conn->created_at];
    }

    public function disconnect(string $businessId): void
    {
        $conn = GoogleConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $conn) {
            return;
        }
        $conn->delete();
        GoogleAccess::release($conn->google_email, $conn->refresh_token_encrypted ?: $conn->access_token_encrypted);
    }

    /** Valid access token, refreshed (and persisted) when within 60s of expiry. */
    public function accessToken(string $businessId): string
    {
        $conn = GoogleConnection::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        if (! $conn) {
            throw new ConnectorException('Google account is not connected. Connect it first.');
        }
        $current = $conn->access_token_encrypted;
        if ($current && (! $conn->expiry_date || $conn->expiry_date->getTimestamp() - time() > 60)) {
            return $current;
        }
        $refresh = $conn->refresh_token_encrypted;
        if (! $refresh) {
            throw new ConnectorException('Google account is not connected. Connect it first.');
        }
        $this->assertConfigured();
        $res = Http::asForm()->timeout(15)->post(self::TOKEN_URL, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw new ConnectorException('Could not obtain a Google access token. Reconnect the Google account.');
        }
        $conn->forceFill([
            'access_token_encrypted' => $res->json('access_token'),
            'expiry_date' => now()->addSeconds((int) $res->json('expires_in', 3600)),
        ])->save();

        return $res->json('access_token');
    }

    // ── Sheets ──────────────────────────────────────────────────────────────

    /** Accepts a full Google Sheets URL or a bare id. */
    public static function parseSpreadsheetId(string $input): string
    {
        return trim(preg_match('#/spreadsheets/d/([a-zA-Z0-9\-_]+)#', $input, $m) ? $m[1] : $input);
    }

    private function sheets(string $businessId): PendingRequest
    {
        return Http::withToken($this->accessToken($businessId))->acceptJson()->timeout(20);
    }

    private function check(Response $res): array
    {
        if ($res->successful()) {
            return $res->json() ?? [];
        }
        $message = match ($res->status()) {
            404 => 'Spreadsheet not found. Check the link and that the connected account can access it.',
            403 => match (collect($res->json('error.details') ?? [])->pluck('reason')->filter()->first()) {
                'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'The spreadsheet permission was not ticked when Google was connected. Disconnect Google, connect it again and allow every permission.',
                'SERVICE_DISABLED' => 'The Google Sheets API is switched off for this server.',
                default => 'The connected Google account does not have access to this spreadsheet.',
            },
            401 => 'Google authorization expired. Reconnect the Google account.',
            default => (string) ($res->json('error.message') ?? 'Google Sheets request failed.'),
        };
        throw new ConnectorException($message, 400);
    }

    public function metadata(string $businessId, string $spreadsheet): array
    {
        $id = self::parseSpreadsheetId($spreadsheet);
        $data = $this->check($this->sheets($businessId)->get(self::SHEETS_URL.'/'.rawurlencode($id), [
            'fields' => 'spreadsheetId,properties.title,sheets.properties',
        ]));

        return [
            'spreadsheet_id' => $data['spreadsheetId'] ?? $id,
            'title' => $data['properties']['title'] ?? null,
            'tabs' => array_map(fn ($s) => [
                'sheet_id' => $s['properties']['sheetId'] ?? null,
                'title' => $s['properties']['title'] ?? null,
                'index' => $s['properties']['index'] ?? null,
                'row_count' => $s['properties']['gridProperties']['rowCount'] ?? null,
                'column_count' => $s['properties']['gridProperties']['columnCount'] ?? null,
            ], $data['sheets'] ?? []),
        ];
    }

    private function valuesUrl(string $spreadsheet, string $range, string $suffix = ''): string
    {
        return self::SHEETS_URL.'/'.rawurlencode(self::parseSpreadsheetId($spreadsheet)).'/values/'.rawurlencode($range).$suffix;
    }

    public function read(string $businessId, string $spreadsheet, string $range): array
    {
        $data = $this->check($this->sheets($businessId)->get($this->valuesUrl($spreadsheet, $range)));

        return ['range' => $data['range'] ?? $range, 'values' => $data['values'] ?? []];
    }

    public function append(string $businessId, string $spreadsheet, string $range, array $values, ?array $headers = null): array
    {
        $http = $this->sheets($businessId);
        // Seed a header row when the sheet's first row is still empty.
        if ($headers) {
            $first = $this->check($http->get($this->valuesUrl($spreadsheet, "{$range}!1:1")));
            if (empty($first['values']) || empty($first['values'][0])) {
                $this->check($http->put($this->valuesUrl($spreadsheet, "{$range}!A1").'?valueInputOption=USER_ENTERED',
                    ['values' => [array_values($headers)]]));
            }
        }
        $data = $this->check($http->post($this->valuesUrl($spreadsheet, $range, ':append').'?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS',
            ['values' => $values]));

        return [
            'updated_range' => $data['updates']['updatedRange'] ?? null,
            'updated_rows' => $data['updates']['updatedRows'] ?? 0,
            'updated_cells' => $data['updates']['updatedCells'] ?? 0,
        ];
    }

    /**
     * Append rows to a sheet tab by name (used by the bot `google_sheet` node and the
     * `append-google-sheet` rule action). The tab name is A1-quoted, so names with spaces or
     * punctuation work; the header row is seeded when the tab's first row is still empty.
     */
    public function appendValues(string $businessId, string $spreadsheet, string $sheetName, array $rows, ?array $headers = null): array
    {
        $tab = self::quoteSheetName($sheetName);
        $http = $this->sheets($businessId);
        $headers = $headers ? array_values(array_map(fn ($h) => (string) $h, $headers)) : null;
        if ($headers && array_filter($headers, fn ($h) => trim($h) !== '')) {
            $first = $this->check($http->get($this->valuesUrl($spreadsheet, "{$tab}!1:1")));
            if (empty($first['values']) || empty($first['values'][0])) {
                $this->check($http->put($this->valuesUrl($spreadsheet, "{$tab}!A1").'?valueInputOption=USER_ENTERED',
                    ['values' => [$headers]]));
            }
        }
        $rows = array_map(fn ($row) => array_values(array_map(fn ($v) => is_scalar($v) || $v === null ? (string) $v : json_encode($v), (array) $row)), $rows);
        $data = $this->check($http->post($this->valuesUrl($spreadsheet, $tab, ':append').'?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS',
            ['values' => $rows]));

        return [
            'updated_range' => $data['updates']['updatedRange'] ?? null,
            'updated_rows' => $data['updates']['updatedRows'] ?? 0,
            'updated_cells' => $data['updates']['updatedCells'] ?? 0,
        ];
    }

    /** "Sheet 1" → "'Sheet 1'" (A1 notation); an already-quoted name is kept. */
    public static function quoteSheetName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || (strlen($name) > 1 && str_starts_with($name, "'") && str_ends_with($name, "'"))) {
            return $name;
        }

        return "'".str_replace("'", "''", $name)."'";
    }

    public function update(string $businessId, string $spreadsheet, string $range, array $values): array
    {
        $data = $this->check($this->sheets($businessId)->put($this->valuesUrl($spreadsheet, $range).'?valueInputOption=USER_ENTERED',
            ['values' => $values]));

        return [
            'updated_range' => $data['updatedRange'] ?? null,
            'updated_rows' => $data['updatedRows'] ?? 0,
            'updated_cells' => $data['updatedCells'] ?? 0,
        ];
    }
}
