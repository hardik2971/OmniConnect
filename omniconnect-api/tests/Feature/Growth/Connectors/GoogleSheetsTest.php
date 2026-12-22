<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\ConnectedAccount;
use App\Models\GoogleConnection;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

class GoogleSheetsTest extends GrowthTestCase
{
    public function test_unconfigured_connect_returns_501(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->getJson('/api/v1/connectors/google/connect', $this->authHeaders())->assertStatus(501);
        $this->getJson('/api/v1/connectors/google/status', $this->authHeaders())->assertOk()->assertJsonPath('data.connected', false);
    }

    public function test_oauth_flow_and_sheets_calls(): void
    {
        config(['services.google.client_id' => 'g-client', 'services.google.client_secret' => 'g-secret']);
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $url = $this->getJson('/api/v1/connectors/google/connect', $this->authHeaders())->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('offline', $q['access_type']);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29', 'refresh_token' => 'r1', 'expires_in' => 3600, 'scope' => 'x']),
            'www.googleapis.com/oauth2/v2/userinfo' => Http::response(['email' => 'me@example.com']),
            'sheets.googleapis.com/v4/spreadsheets/abc123/values/*:append*' => Http::response(['updates' => ['updatedRange' => 'Sheet1!A2:B2', 'updatedRows' => 1, 'updatedCells' => 2]]),
            'sheets.googleapis.com/v4/spreadsheets/abc123/values/*' => Http::response(['range' => 'Sheet1!A1:B2', 'values' => [['a', 'b']]]),
            'sheets.googleapis.com/v4/spreadsheets/abc123*' => Http::response(['spreadsheetId' => 'abc123', 'properties' => ['title' => 'Leads'],
                'sheets' => [['properties' => ['sheetId' => 0, 'title' => 'Sheet1', 'index' => 0]]]]),
            'oauth2.googleapis.com/revoke' => Http::response([], 200),
        ]);
        $this->get('/api/v1/connectors/google/callback?code=c&state='.urlencode($q['state']))->assertRedirectContains('google=connected');
        $conn = GoogleConnection::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('me@example.com', $conn->google_email);
        $this->assertSame('r1', $conn->refresh_token_encrypted);
        $this->assertStringNotContainsString('r1', (string) $conn->getRawOriginal('refresh_token_encrypted'));

        $this->getJson('/api/v1/connectors/google/access-token', $this->authHeaders())->assertOk()->assertJsonPath('data.access_token', 'ya29');
        $this->postJson('/api/v1/connectors/google/sheets/metadata', ['spreadsheet' => 'https://docs.google.com/spreadsheets/d/abc123/edit'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.title', 'Leads')
            ->assertJsonPath('data.spreadsheet_id', 'abc123')
            ->assertJsonPath('data.tabs.0.title', 'Sheet1');
        $this->postJson('/api/v1/connectors/google/sheets/read', ['spreadsheet' => 'abc123', 'range' => 'Sheet1!A1:B2'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.values.0.1', 'b');
        // The Integrations screen previews a picked tab with an A1-quoted range.
        $this->postJson('/api/v1/connectors/google/sheets/read', ['spreadsheet' => 'abc123', 'range' => "'Sheet1'!A1:Z10"], $this->authHeaders())
            ->assertOk()->assertJsonStructure(['data' => ['range', 'values']]);
        // The key is `spreadsheet` (not `spreadsheet_id`).
        $this->postJson('/api/v1/connectors/google/sheets/metadata', ['spreadsheet_id' => 'abc123'], $this->authHeaders())
            ->assertStatus(422);
        $this->postJson('/api/v1/connectors/google/sheets/append', ['spreadsheet' => 'abc123', 'range' => 'Sheet1', 'values' => [['x', 'y']]], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.updated_rows', 1);
        $this->postJson('/api/v1/connectors/google/disconnect', [], $this->authHeaders())->assertOk();
        $this->assertSame(0, GoogleConnection::withoutGlobalScopes()->count());
    }

    public function test_disconnecting_sheets_keeps_the_calendar_of_the_same_person_signed_in(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $sheets = fn () => $this->inTenant(fn () => GoogleConnection::create(['google_email' => 'me@example.com', 'access_token_encrypted' => 'a', 'refresh_token_encrypted' => 'r']));
        $sheets();
        $this->inTenant(fn () => ConnectedAccount::create(['provider' => 'google_calendar', 'external_id' => 'me@example.com', 'access_token_encrypted' => 'c', 'refresh_token_encrypted' => 'cr']));
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response([], 200)]);
        $this->postJson('/api/v1/connectors/google/disconnect', [], $this->authHeaders())->assertOk();
        Http::assertNothingSent();

        $this->deleteJson('/api/v1/connected-accounts/google_calendar', [], $this->authHeaders())->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/revoke') && $r['token'] === 'cr');
    }

    public function test_a_refused_sheet_says_why(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->inTenant(fn () => GoogleConnection::create(['google_email' => 'me@example.com', 'access_token_encrypted' => 'a', 'refresh_token_encrypted' => 'r', 'expiry_date' => now()->addHour()]));
        $details = [];
        Http::fake(function () use (&$details) {
            return Http::response(['error' => ['message' => 'no', 'details' => $details]], 403);
        });
        foreach (['ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'not ticked', 'SERVICE_DISABLED' => 'switched off', '' => 'does not have access'] as $reason => $words) {
            $details = $reason ? [['reason' => $reason]] : [];
            $this->assertStringContainsString($words, $this->postJson('/api/v1/connectors/google/sheets/metadata', ['spreadsheet' => 'abc'], $this->authHeaders())->assertStatus(400)->json('message'));
        }
    }

    public function test_expired_token_is_refreshed(): void
    {
        config(['services.google.client_id' => 'g-client', 'services.google.client_secret' => 'g-secret']);
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->inTenant(fn () => GoogleConnection::create(['access_token_encrypted' => 'old', 'refresh_token_encrypted' => 'r', 'expiry_date' => now()->subMinute()]));
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh', 'expires_in' => 3600])]);
        $this->getJson('/api/v1/connectors/google/access-token', $this->authHeaders())->assertOk()->assertJsonPath('data.access_token', 'fresh');
        $this->assertSame('fresh', GoogleConnection::withoutGlobalScopes()->first()->access_token_encrypted);
    }
}
