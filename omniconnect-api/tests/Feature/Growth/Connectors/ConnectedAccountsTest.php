<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\Appointment;
use App\Models\ConnectedAccount;
use App\Models\Contact;
use App\Models\CrmContactLink;
use App\Models\Product;
use App\Models\ShopifyConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/** Salesforce, Zoho CRM, Google Calendar and Shopify products, against made-up answers of those services. */
class ConnectedAccountsTest extends GrowthTestCase
{
    private array $calls = [];

    /** @var callable */
    private $answer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'g', 'services.google.client_secret' => 's', 'services.salesforce.client_id' => 'sf', 'services.salesforce.client_secret' => 's',
            'services.zoho.client_id' => 'z', 'services.zoho.client_secret' => 's', 'services.frontend_url' => 'https://front.test']);
        Http::preventStrayRequests();
        $this->answer = fn () => Http::response([]);
        Http::fake(function ($r) {
            $this->calls[] = ['method' => $r->method(), 'url' => $r->url(), 'data' => $r->data(), 'auth' => $r->header('Authorization')[0] ?? null];

            return ($this->answer)($r, strtok($r->url(), '?'));
        });
    }

    private function account(string $provider, array $more = []): ConnectedAccount
    {
        return $this->inTenant(fn () => ConnectedAccount::create($more + ['provider' => $provider, 'external_id' => 'x', 'access_token_encrypted' => 'OLD', 'refresh_token_encrypted' => 'R',
            'base_url' => $provider === 'zoho' ? 'https://www.zohoapis.in' : 'https://acme.my.salesforce.com']));
    }

    private function sent(string $method, string $part): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === $method && str_contains($c['url'], $part)));
    }

    public function test_salesforce_sign_in_sync_both_ways_and_later_changes(): void
    {
        $this->createTenant();
        $known = $this->makeContact('919876543210', ['name' => 'Known Person']);
        $this->answer = fn ($r, $url) => match (true) {
            str_ends_with($url, '/oauth2/token') => Http::response(['access_token' => 'T1', 'refresh_token' => 'R1', 'instance_url' => 'https://acme.my.salesforce.com']),
            str_ends_with($url, '/userinfo') => Http::response(['organization_id' => 'ORG', 'email' => 'me@acme.test']),
            str_ends_with($url, '/query') => Http::response(['nextRecordsUrl' => '/services/data/v62.0/query/next-1', 'records' => [
                ['Id' => '003A', 'Name' => 'Asha Rao', 'MobilePhone' => '+44 7700 900123', 'Email' => 'asha@example.com'],
                ['Id' => '003B', 'Name' => 'No Code', 'Phone' => '98765 00000', 'Email' => null],
            ]]),
            str_ends_with($url, '/query/next-1') => Http::response(['records' => [['Id' => '003C', 'Name' => 'K. Person', 'Phone' => '+91 98765 43210', 'Email' => 'known@example.com']]]),
            // Salesforce takes field names only, never objects.
            str_ends_with($url, '/parameterizedSearch') => $r['sobjects'][0]['fields'] === ['Id'] ? Http::response(['searchRecords' => []])
                : Http::response([['message' => "No such column '{' on entity 'Contact'", 'errorCode' => 'INVALID_FIELD']], 400),
            $r->method() === 'POST' => Http::response(['id' => '003NEW', 'success' => true], 201),
            default => Http::response(null, 204),
        };
        $h = $this->authHeaders();
        parse_str(parse_url($this->postJson('/api/v1/connected-accounts/salesforce/start', [], $h)->assertOk()->json('data.url'), PHP_URL_QUERY), $q);
        $this->postJson('/api/v1/connected-accounts/salesforce/finish', ['code' => 'c', 'state' => $q['state']], $h)->assertOk()->assertJsonPath('data.name', 'me@acme.test');
        $verifier = $this->sent('POST', '/oauth2/token')[0]['data']['code_verifier'];
        $this->assertSame($q['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));

        $this->postJson('/api/v1/connected-accounts/salesforce/sync', [], $h)->assertOk();
        $row = collect($this->getJson('/api/v1/connected-accounts', $h)->assertOk()->json('data'))->firstWhere('provider', 'salesforce');
        $this->assertSame('idle', $row['sync']['status'], json_encode($row));
        $this->assertSame(2, $row['sync']['imported'], 'one new person, one filled e-mail address');
        $this->assertSame(['Known Person', 'known@example.com'], [$known->fresh()->name, $known->fresh()->email], 'a name here is never replaced');
        $this->assertNull($this->inTenant(fn () => Contact::where('name', 'No Code')->first()), 'no country code chosen');
        $this->assertSame([], $this->sent('POST', '/sobjects/Contact'), 'linked people are not sent back');

        $this->patchJson('/api/v1/contacts/'.$known->id, ['name' => 'Known Renamed'], $h)->assertOk();
        $this->assertSame(['FirstName' => 'Known', 'LastName' => 'Renamed', 'MobilePhone' => '+919876543210', 'Email' => 'known@example.com'], $this->sent('PATCH', '/sobjects/Contact/003C')[0]['data']);
        $this->postJson('/api/v1/contacts', ['name' => 'Brand New', 'country_code' => '91', 'contact_no' => '9000000001'], $h)->assertCreated();
        $this->assertSame('New', $this->sent('POST', '/sobjects/Contact')[0]['data']['LastName']);

        $this->patchJson('/api/v1/connected-accounts/salesforce', ['country_code' => '91'], $h)->assertOk()->assertJsonPath('data.settings.country_code', '91');
        $this->postJson('/api/v1/connected-accounts/salesforce/sync', [], $h)->assertOk();
        $this->assertSame('919876500000', $this->inTenant(fn () => Contact::where('name', 'No Code')->value('wa_id')));
    }

    /** Zoho refuses every search, and so every new contact we send, without its own search permission. */
    public function test_zoho_sign_in_asks_for_the_search_permission(): void
    {
        $this->createTenant();
        parse_str(parse_url($this->postJson('/api/v1/connected-accounts/zoho/start', [], $this->authHeaders())->assertOk()->json('data.url'), PHP_URL_QUERY), $q);
        $this->assertSame('ZohoCRM.modules.contacts.ALL,ZohoCRM.org.READ,ZohoSearch.securesearch.READ,ZohoCRM.settings.fields.READ', $q['scope']);
    }

    public function test_zoho_renews_its_token_and_reports_errors_inside_good_answers(): void
    {
        $this->createTenant();
        $a = $this->account('zoho', ['expires_at' => now()->subMinute(), 'settings' => ['accounts_url' => 'https://accounts.zoho.in']]);
        $code = 'DUPLICATE_DATA';
        $this->answer = function ($r, $url) use (&$code) {
            return match (true) {
                str_ends_with($url, '/oauth/v2/token') => Http::response(['access_token' => 'NEW', 'expires_in' => 3600]),
                str_ends_with($url, '/search') => Http::response(null, 204),
                default => Http::response(['data' => [['code' => $code, 'message' => 'not saved', 'details' => ['id' => '42']]]], 200),
            };
        };
        $contact = null;
        try {
            $contact = $this->makeContact('919876543210', ['name' => 'Solo']);
        } catch (\Throwable) {
            // the sync queue runs the job at once and passes its error on
        }
        $this->assertStringStartsWith('https://accounts.zoho.in/', $this->calls[0]['url']);
        $this->assertSame('Zoho-oauthtoken NEW', $this->sent('POST', '/crm/v6/Contacts')[0]['auth']);
        $this->assertStringContainsString('not saved', (string) $a->fresh()->last_error);
        $this->assertSame(0, CrmContactLink::withoutGlobalScopes()->count());

        $code = 'SUCCESS';
        $this->inTenant(fn () => Contact::where('name', 'Solo')->sole()->update(['name' => 'Solo Two']));
        $this->assertSame('42', CrmContactLink::withoutGlobalScopes()->sole()->external_id);
        $this->assertNull($a->fresh()->last_error);
        $this->assertCount(1, $this->sent('POST', '/oauth/v2/token'), 'the new token is kept');
        $this->postJson('/api/v1/connected-accounts/zoho/finish', ['code' => 'c', 'state' => 'x', 'server' => 'https://evil.test'], $this->authHeaders())->assertStatus(422);
    }

    public function test_appointments_appear_in_google_calendar_and_busy_times_block_booking(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 03:00:00', 'UTC')); // a Monday, 08:30 in India
        $this->createTenant();
        $h = $this->authHeaders();
        $hours = collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])->map(fn ($d) => ['day' => $d, 'enabled' => true, 'start' => '09:00', 'end' => '12:00'])->all();
        $staff = $this->postJson('/api/v1/staff', ['name' => 'Ravi', 'working_hours' => $hours], $h)->assertCreated()->json('data.id');
        $link = $this->postJson('/api/v1/scheduling-links', ['name' => 'Visit', 'duration_minutes' => 60, 'buffer_minutes' => 0, 'min_notice_minutes' => 0, 'staff_ids' => [$staff]], $h)->assertCreated()->json('data');
        $this->account('google_calendar', ['base_url' => null, 'expires_at' => now()->addMonth()]);
        $this->patchJson('/api/v1/connected-accounts/google-calendar', ['staff_member_id' => $staff], $h)->assertNotFound();
        $this->patchJson('/api/v1/connected-accounts/google_calendar', ['staff_member_id' => $staff], $h)->assertOk();

        $exists = false;
        $this->answer = function ($r, $url) use (&$exists) {
            if (str_ends_with($url, '/freeBusy')) {
                return Http::response(['calendars' => ['primary' => ['busy' => [['start' => '2026-12-14T04:30:00Z', 'end' => '2026-12-14T05:00:00Z']]]]]); // 10:00 to 10:30
            }
            if ($r->method() === 'PUT' && ! $exists) {
                return Http::response(['error' => ['message' => 'Not Found']], 404);
            }
            $exists = true;

            return Http::response(['id' => 'e']);
        };
        $slots = $this->getJson("/api/v1/booking/{$link['slug']}/slots?from=2026-12-14&to=2026-12-14&timezone=Asia/Kolkata")->assertOk()->json('data');
        $this->assertStringNotContainsString('2026-12-14T04:30', json_encode($slots));
        $this->assertStringContainsString('2026-12-14T03:30', json_encode($slots));
        $book = fn (string $at) => $this->postJson("/api/v1/booking/{$link['slug']}", ['starts_at' => $at, 'name' => 'Asha', 'country_code' => '91', 'phone' => '9876543210']);
        $book('2026-12-14T04:30:00Z')->assertStatus(422);
        $book('2026-12-14T03:30:00Z')->assertCreated();

        $a = Appointment::withoutGlobalScopes()->sole();
        $event = $this->sent('POST', '/calendars/primary/events')[0]['data'];
        $this->assertSame(str_replace('-', '', $a->id), $event['id']);
        $this->assertSame(['Asha · Visit', '2026-12-14T03:30:00Z', 'opaque'], [$event['summary'], $event['start']['dateTime'], $event['transparency']]);
        $this->patchJson('/api/v1/appointments/'.$a->id, ['status' => 'cancelled'], $h)->assertOk();
        $this->assertCount(1, $this->sent('DELETE', '/events/'.$event['id']));
    }

    public function test_shopify_products_are_copied_and_removed_ones_disappear(): void
    {
        $this->createTenant();
        $h = $this->authHeaders();
        $c = $this->inTenant(fn () => ShopifyConnection::create(['shop_domain' => 'acme.myshopify.com', 'access_token_encrypted' => 'T', 'scope' => 'read_orders', 'currency' => 'INR']));
        $this->getJson('/api/v1/connectors/shopify/products', $h)->assertOk()->assertJsonPath('data.needs_permission', true);
        $this->postJson('/api/v1/connectors/shopify/products/sync', [], $h)->assertStatus(409);
        $c->update(['scope' => 'read_orders,read_products']);

        $row = fn (int $id, string $title, array $variant = [], array $more = []) => $more + ['id' => "gid://shopify/Product/$id", 'title' => $title, 'description' => 'Nice', 'onlineStoreUrl' => "https://acme.test/p/$id", 'updatedAt' => '2026-12-01T00:00:00Z',
            'tracksInventory' => true, 'totalInventory' => 3, 'featuredMedia' => ['preview' => ['image' => ['url' => 'https://cdn.shopify.com/a.png']]], 'variants' => ['nodes' => [$variant + ['sku' => "S$id", 'price' => '80.00', 'compareAtPrice' => '100.00', 'availableForSale' => true]]]];
        $pages = [[$row(1, 'Mug')], [$row(2, 'Cap', ['compareAtPrice' => null, 'availableForSale' => false], ['totalInventory' => 0])]];
        $this->answer = function ($r) use (&$pages) {
            $n = empty(json_decode($r->body(), true)['variables']['after']) ? 0 : 1;

            return Http::response(['data' => ['shop' => ['currencyCode' => 'INR'], 'products' => ['nodes' => $pages[$n] ?? [], 'pageInfo' => ['hasNextPage' => isset($pages[$n + 1]), 'endCursor' => 'c1']]]]);
        };
        $x = $this->postJson('/api/v1/connectors/shopify/products/sync', [], $h);
        $this->assertSame(200, $x->status(), $x->getContent());
        $this->getJson('/api/v1/connectors/shopify/products', $h)->assertJsonPath('data.products_count', 2)->assertJsonPath('data.syncing', false)->assertJsonPath('data.error', null);
        $mug = $this->inTenant(fn () => Product::where('name', 'Mug')->sole());
        $cap = $this->inTenant(fn () => Product::where('name', 'Cap')->sole());
        $this->assertSame(['100.00', '80.00', 3, 'in_stock', 'shopify'], [$mug->price, $mug->sale_price, $mug->stock, $mug->availability, $mug->source]);
        $this->assertSame(['80.00', null, 0, 'out_of_stock'], [$cap->price, $cap->sale_price, $cap->stock, $cap->availability]);
        $this->deleteJson('/api/v1/products/'.$mug->id, [], $h)->assertStatus(409);

        $this->travel(1)->day();
        $pages = [[$row(1, 'Big mug')]];
        $this->artisan('shopify:sync-products')->assertSuccessful();
        $this->assertSame(['Big mug'], $this->inTenant(fn () => Product::pluck('name')->all()));
    }
}
