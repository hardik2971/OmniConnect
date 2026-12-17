<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Services\Channels\SmsDriver;
use App\Services\Phone\PhoneCallService;
use App\Services\Phone\PhoneLineService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /webhooks/phone — Twilio asks here what to do on every step of a call. */
class PhoneWebhookController extends Controller
{
    public function __construct(private PhoneCallService $calls) {}

    public function answer(Request $request, string $line): Response
    {
        return $this->run($request, $line, 'answer', fn ($l, $p) => $this->calls->incoming($l, $p));
    }

    /** The end of a call somebody made to us. */
    public function status(Request $request, string $line): Response
    {
        return $this->run($request, $line, 'status', function ($l, $p) {
            $call = PhoneCall::where('phone_line_id', $l->id)->where('external_id', (string) ($p['CallSid'] ?? ''))->first();
            if ($call) {
                $this->calls->finished($call, $p);
            }

            return PhoneCallService::xml('');
        });
    }

    public function call(Request $request, string $line, string $call, string $step): Response
    {
        return $this->run($request, $line, "calls/$call/$step", function ($l, $p) use ($call, $step) {
            $c = PhoneCall::with(['bot.aiChatbot', 'campaign', 'contact'])->where('phone_line_id', $l->id)->findOrFail($call);
            if ($step === 'status' || $step === 'recording') {
                $step === 'status' ? $this->calls->finished($c, $p) : $this->calls->recorded($c, $p);

                return PhoneCallService::xml('');
            }

            return match ($step) {
                'start' => $this->calls->start($l, $c, $p),
                'transferred' => $this->calls->transferred($c, $p),
                default => $this->calls->turn($l, $c, $p),
            };
        });
    }

    private function run(Request $request, string $id, string $path, callable $do): Response
    {
        $line = PhoneLine::withoutGlobalScopes()->where('status', PhoneLine::CONNECTED)->find($id);
        if (! $line) {
            return response('Unknown number.', 404);
        }
        // Read from the raw body: Laravel trims fields, and the signature covers them as sent.
        parse_str($request->getContent(), $payload);
        if (! hash_equals(SmsDriver::signature($line->secret('auth_token'), PhoneLineService::url($line, $path), $payload), (string) $request->header('X-Twilio-Signature'))) {
            return response('Invalid signature.', 401);
        }

        return response(Tenant::run($line->business_id, fn () => $do($line, $payload)), 200)->header('Content-Type', 'text/xml');
    }
}
