<?php

namespace Tests\Feature\Core;

use App\Models\Notification;
use App\Models\PushSubscription;
use App\Services\Notifications\FcmService;
use App\Services\Notifications\PushService;
use App\Support\Jwt;
use App\Support\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Android (FCM HTTP v1) and iOS (APNs) push delivery, token cleanup and the unconfigured no-op. */
class MobilePushTest extends CoreTestCase
{
    private static ?array $rsa = null;

    private static ?array $ec = null;

    private ?string $credentialsFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.vapid.public_key' => null, 'services.vapid.private_key' => null,
            'services.fcm' => ['credentials' => null, 'project_id' => null, 'client_email' => null, 'private_key' => null],
            'services.apns' => ['key_id' => null, 'team_id' => null, 'private_key' => null, 'bundle_id' => null, 'production' => false],
        ]);
        self::$rsa ??= $this->keyPair(OPENSSL_KEYTYPE_RSA);
        self::$ec ??= $this->keyPair(OPENSSL_KEYTYPE_EC);
        $this->createTenant();
    }

    protected function tearDown(): void
    {
        if ($this->credentialsFile && is_file($this->credentialsFile)) {
            @unlink($this->credentialsFile);
        }
        parent::tearDown();
    }

    /** [private PEM, public PEM]. A throwaway openssl.cnf keeps key generation working on Windows builds without one. */
    private function keyPair(int $type): array
    {
        $cnf = tempnam(sys_get_temp_dir(), 'ocnf');
        file_put_contents($cnf, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
        $opts = ['config' => $cnf, 'private_key_type' => $type];
        $opts += $type === OPENSSL_KEYTYPE_EC ? ['curve_name' => 'prime256v1', 'private_key_bits' => 384] : ['private_key_bits' => 2048];
        $key = openssl_pkey_new($opts);
        openssl_pkey_export($key, $pem, null, ['config' => $cnf]);
        @unlink($cnf);

        return [$pem, openssl_pkey_get_details($key)['key']];
    }

    private function subscribe(string $provider, string $token): PushSubscription
    {
        return Tenant::run($this->business->id, fn () => PushSubscription::create([
            'user_id' => $this->owner->id, 'device_id' => $provider.'-'.$token, 'provider' => $provider,
            'platform' => $provider === 'fcm' ? 'android' : 'ios', 'token' => $token,
        ]));
    }

    private function send(array $message = []): int
    {
        return app(PushService::class)->sendToUsers($this->business->id, [$this->owner->id], $message + [
            'title' => 'New message', 'body' => 'Hello there', 'type' => 'conversation', 'conversation_id' => 'conv-1',
        ]);
    }

    private function claims(string $jwt): array
    {
        [$h, $p] = explode('.', $jwt);

        return [json_decode(Jwt::b64urlDecode($h), true), json_decode(Jwt::b64urlDecode($p), true)];
    }

    /** 64-byte r||s → DER, to verify an ES256 signature with openssl_verify. */
    private function rawToDer(string $raw): string
    {
        $int = function (string $v) {
            $v = ltrim($v, "\x00");
            if ($v === '' || ord($v[0]) & 0x80) {
                $v = "\x00".$v;
            }

            return "\x02".chr(strlen($v)).$v;
        };
        $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32));

        return "\x30".chr(strlen($seq)).$seq;
    }

    public function test_fcm_delivers_with_service_account_file_and_deactivates_dead_tokens_only(): void
    {
        $this->credentialsFile = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentialsFile, json_encode([
            'type' => 'service_account', 'project_id' => 'demo-project',
            'client_email' => 'push@demo-project.iam.gserviceaccount.com', 'private_key' => self::$rsa[0],
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config(['services.fcm.credentials' => $this->credentialsFile]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            'fcm.googleapis.com/*' => function (Request $request) {
                return match ($request['message']['token'] ?? null) {
                    'tok-good' => Http::response(['name' => 'projects/demo-project/messages/1']),
                    'tok-dead' => Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
                        'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404),
                    'tok-badtoken' => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT',
                        'message' => 'The registration token is not a valid FCM registration token']], 400),
                    default => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Invalid value at message.data']], 400),
                };
            },
        ]);

        $good = $this->subscribe('fcm', 'tok-good');
        $dead = $this->subscribe('fcm', 'tok-dead');
        $badToken = $this->subscribe('fcm', 'tok-badtoken');
        $ourBug = $this->subscribe('fcm', 'tok-payload');

        $this->assertSame(1, $this->send());

        $this->assertTrue($good->fresh()->is_active);
        $this->assertNotNull($good->fresh()->last_used_at);
        $this->assertFalse($dead->fresh()->is_active);       // UNREGISTERED
        $this->assertFalse($badToken->fresh()->is_active);   // INVALID_ARGUMENT about the token
        $this->assertTrue($ourBug->fresh()->is_active);      // INVALID_ARGUMENT about our payload: never wipe devices

        // One OAuth exchange (cached for every send): JWT-bearer grant, RS256 assertion signed by the service account.
        $oauth = Http::recorded(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com'));
        $this->assertCount(1, $oauth);
        [$req] = $oauth->first();
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $req['grant_type']);
        [$header, $claims] = $this->claims($req['assertion']);
        $this->assertSame('RS256', $header['alg']);
        $this->assertSame('push@demo-project.iam.gserviceaccount.com', $claims['iss']);
        $this->assertSame(FcmService::SCOPE, $claims['scope']);
        $this->assertSame('https://oauth2.googleapis.com/token', $claims['aud']);
        [$h, $p, $s] = explode('.', $req['assertion']);
        $this->assertSame(1, openssl_verify("$h.$p", Jwt::b64urlDecode($s), self::$rsa[1], OPENSSL_ALGO_SHA256));

        Http::assertSent(function (Request $r) {
            if ($r->url() !== 'https://fcm.googleapis.com/v1/projects/demo-project/messages:send' || ($r['message']['token'] ?? null) !== 'tok-good') {
                return false;
            }
            $m = json_decode($r->body(), true)['message'];

            return $r->hasHeader('Authorization', 'Bearer ya29.test')
                && $m['notification'] === ['title' => 'New message', 'body' => 'Hello there']
                && $m['android']['priority'] === 'HIGH'
                && $m['android']['notification']['channel_id'] === 'push_default'
                && $m['data']['conversation_id'] === 'conv-1'
                && $m['data']['business_id'] === $this->business->id
                && ! isset($m['android']['collapse_key']);
        });
    }

    public function test_fcm_call_is_data_only_and_silent_uses_the_silent_channel(): void
    {
        $fcm = app(FcmService::class);
        $call = $fcm->message('t', ['title' => 'Incoming call', 'body' => 'Asha', 'call_id' => 'call-1', 'type' => 'call'])['message'];
        $this->assertArrayNotHasKey('notification', $call);
        $this->assertArrayNotHasKey('notification', $call['android']);
        $this->assertSame(['type' => 'call', 'call_id' => 'call-1', 'title' => 'Incoming call', 'body' => 'Asha'], (array) $call['data']);

        $silent = $fcm->message('t', ['title' => 'x', 'body' => 'y'], ['silent' => true])['message'];
        $this->assertSame('push_silent', $silent['android']['notification']['channel_id']);
    }

    public function test_apns_delivers_over_http2_with_es256_token_badge_and_thread_and_drops_unregistered(): void
    {
        config(['services.apns' => [
            'key_id' => 'KEY123', 'team_id' => 'TEAM456', 'bundle_id' => 'app.omniconnect.ios', 'production' => false,
            // Stored single-line in .env with escaped newlines.
            'private_key' => str_replace("\n", '\n', self::$ec[0]),
        ]]);
        Http::fake([
            'api.sandbox.push.apple.com/*' => function (Request $request) {
                return match (true) {
                    str_ends_with($request->url(), '/apns-good') => Http::response('', 200, ['apns-id' => 'abc']),
                    str_ends_with($request->url(), '/apns-gone') => Http::response(['reason' => 'Unregistered', 'timestamp' => 1700000000000], 410),
                    default => Http::response(['reason' => 'BadDeviceToken'], 400),
                };
            },
        ]);

        Tenant::run($this->business->id, function () {
            Notification::create(['user_id' => $this->owner->id, 'type' => 'system', 'title' => 'Unread 1']);
            Notification::create(['user_id' => null, 'type' => 'system', 'title' => 'Unread 2']);
            Notification::create(['user_id' => $this->owner->id, 'type' => 'system', 'title' => 'Read', 'read_at' => now()]);
        });
        $good = $this->subscribe('apns', 'apns-good');
        $gone = $this->subscribe('apns', 'apns-gone');
        $wrongEnv = $this->subscribe('apns', 'apns-bad');

        $this->assertSame(1, $this->send());

        $this->assertTrue($good->fresh()->is_active);
        $this->assertFalse($gone->fresh()->is_active);       // 410 Unregistered
        $this->assertTrue($wrongEnv->fresh()->is_active);    // BadDeviceToken is an environment mismatch, not a dead device

        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/3/device/apns-good'));
        $this->assertCount(1, $sent);
        [$req] = $sent->first();
        $this->assertSame('https://api.sandbox.push.apple.com/3/device/apns-good', $req->url());
        $this->assertSame('app.omniconnect.ios', $req->header('apns-topic')[0]);
        $this->assertSame('alert', $req->header('apns-push-type')[0]);
        $this->assertSame('10', $req->header('apns-priority')[0]);
        $this->assertFalse($req->hasHeader('apns-collapse-id'));

        $jwt = substr($req->header('authorization')[0], strlen('bearer '));
        [$header, $claims] = $this->claims($jwt);
        $this->assertSame(['alg' => 'ES256', 'kid' => 'KEY123'], array_intersect_key($header, ['alg' => 1, 'kid' => 1]));
        $this->assertSame('TEAM456', $claims['iss']);
        [$h, $p, $s] = explode('.', $jwt);
        $this->assertSame(1, openssl_verify("$h.$p", $this->rawToDer(Jwt::b64urlDecode($s)), self::$ec[1], OPENSSL_ALGO_SHA256));

        $body = json_decode($req->body(), true);
        $this->assertSame(['title' => 'New message', 'body' => 'Hello there'], $body['aps']['alert']);
        $this->assertSame('default', $body['aps']['sound']);
        $this->assertSame(2, $body['aps']['badge']);
        $this->assertSame('conv_conv-1', $body['aps']['thread-id']);
        $this->assertSame('conv-1', $body['conversation_id']); // custom keys are siblings of aps
        $this->assertSame($this->business->id, $body['business_id']);

        // Production builds go to the production host.
        config(['services.apns.production' => true]);
        Http::fake(['api.push.apple.com/*' => Http::response('', 200)]);
        $this->send();
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.push.apple.com/3/device/apns-good');
    }

    public function test_unconfigured_transports_skip_silently_with_a_debug_log(): void
    {
        Log::spy();
        $fcm = $this->subscribe('fcm', 'tok-1');
        $apns = $this->subscribe('apns', 'apns-1');

        $this->assertSame(0, $this->send());
        Http::assertNothingSent();
        Log::shouldHaveReceived('debug')->withArgs(fn ($msg) => str_contains($msg, 'Push skipped'));
        $this->assertTrue($fcm->fresh()->is_active);
        $this->assertTrue($apns->fresh()->is_active);

        // Only APNs configured: the FCM row is left alone, iOS still gets delivered.
        config(['services.apns' => ['key_id' => 'K', 'team_id' => 'T', 'bundle_id' => 'b', 'production' => false, 'private_key' => self::$ec[0]]]);
        Http::fake(['api.sandbox.push.apple.com/*' => Http::response('', 200)]);
        $this->assertSame(1, $this->send());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'fcm.googleapis.com') || str_contains($r->url(), 'oauth2'));
    }
}
