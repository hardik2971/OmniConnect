<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\PhoneLine;
use App\Services\Phone\ExotelLineService;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /webhooks/exotel/{line}/{token}/{step} — Exotel's App Bazaar applets and status callbacks for one Exotel line.
 * Exotel signs nothing, so the address holds the line's own unguessable token; the account SID and the ExoPhone are
 * checked when Exotel sends them. Answers follow Exotel's applet contract (plain 200 / JSON), not our envelope.
 */
class ExotelPhoneWebhookController extends Controller
{
    public function __construct(private ExotelLineService $exotel) {}

    public function handle(Request $request, string $line, string $token, string $step): Response|JsonResponse
    {
        $l = PhoneLine::withoutGlobalScopes()->where('status', PhoneLine::CONNECTED)->where('provider', PhoneLine::EXOTEL)->find($line);
        $expected = $l?->secret('webhook_token') ?? '';
        if (! $l || $expected === '' || ! hash_equals($expected, $token)) {
            return response('Unknown number.', 404);
        }
        // Applets send query fields (GET); the status callback sends JSON or a form (POST).
        $p = array_merge($request->query(), $request->isJson() ? (array) $request->json()->all() : $request->post());
        $sid = (string) ($p['AccountSid'] ?? '');
        if ($sid !== '' && ! hash_equals($l->secret('account_sid'), $sid)) {
            return response('Wrong account.', 403);
        }
        // Before the Connect applet CallTo is the ExoPhone that was called.
        $to = (string) ($p['CallTo'] ?? '');
        if ($step === 'passthru' && empty($p['DialCallStatus']) && Phone::digits($to) !== '' && substr(Phone::digits($to), -10) !== substr(Phone::digits($l->number), -10)) {
            return response('Wrong number.', 403);
        }

        return Tenant::run($l->business_id, function () use ($l, $step, $p) {
            if ($step === 'connect') {
                $ring = $this->exotel->ringList($l);

                return $ring ? response()->json($ring) : response()->json(['message' => 'Nobody to ring right now.'], 404);
            }
            $step === 'passthru' ? $this->exotel->passthru($l, $p) : $this->exotel->status($l, $p);

            return response('OK', 200);
        });
    }
}
