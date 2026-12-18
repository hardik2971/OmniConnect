<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\BotMedia;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Services\Channels\SmsDriver;
use App\Services\Phone\PhoneCallService;
use App\Services\Phone\PhoneLineService;
use App\Services\Phone\VoiceFlowRunner;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /webhooks/phone — Twilio asks here what to do on every step of a call. */
class PhoneWebhookController extends Controller
{
    public function __construct(private PhoneCallService $calls, private VoiceFlowRunner $flows) {}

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
            if ($step === 'status' || $step === 'recording' || $step === 'voicemail') {
                match ($step) {
                    'status' => $this->calls->finished($c, $p),
                    'recording' => $this->calls->recorded($c, $p),
                    default => $this->flows->voicemail($c, $p),
                };

                return PhoneCallService::xml('');
            }
            if ($step === 'flow') {
                return $this->flows->resume($l, $c, $p);
            }

            return match ($step) {
                'start' => $this->calls->start($l, $c, $p),
                'transferred' => $this->calls->transferred($c, $p),
                default => $this->calls->turn($l, $c, $p),
            };
        });
    }

    /** An audio file of a voice flow, fetched by Twilio with a short-lived signed address. */
    public function audio(Request $request, string $line, string $media): Response|StreamedResponse
    {
        $l = PhoneLine::withoutGlobalScopes()->where('status', PhoneLine::CONNECTED)->where('provider', PhoneLine::TWILIO)->find($line);
        if (! $l || ! $request->hasValidRelativeSignature()) {
            return response('Not found.', 404);
        }
        $file = Tenant::run($l->business_id, fn () => BotMedia::where('media_type', 'audio')->find($media));
        $disk = Storage::disk('public');
        if (! $file || ! $disk->exists(BotMedia::pathFor($file->sys_filename))) {
            return response('Not found.', 404);
        }

        return $disk->response(BotMedia::pathFor($file->sys_filename), null, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function run(Request $request, string $id, string $path, callable $do): Response
    {
        // Twilio numbers only: an Exotel line has no auth token to check a signature with.
        $line = PhoneLine::withoutGlobalScopes()->where('status', PhoneLine::CONNECTED)->where('provider', PhoneLine::TWILIO)->find($id);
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
