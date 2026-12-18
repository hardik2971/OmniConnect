<?php

namespace App\Services\Exotel;

use App\Exceptions\WhatsAppException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Exotel's v1 REST API for one workspace's own account: https://{subdomain}/v1/Accounts/{sid}/…json with basic
 * auth API key:API token. Shared by the SMS channel and phone lines. Failures become WhatsAppException with a
 * plain-words message (Exotel's own text when it has one); 404 can be returned instead of thrown.
 */
class ExotelClient
{
    /** Singapore and Mumbai clusters. The account's cluster is shown in Settings, API settings of the dashboard. */
    public const SUBDOMAINS = ['api.exotel.com', 'api.in.exotel.com'];

    public function __construct(
        public readonly string $apiKey,
        public readonly string $apiToken,
        public readonly string $accountSid,
        public readonly string $subdomain = 'api.exotel.com',
    ) {}

    /** From saved credentials: api_key, api_token, account_sid, subdomain. */
    public static function fromCredentials(array $c): self
    {
        return new self((string) ($c['api_key'] ?? ''), (string) ($c['api_token'] ?? ''), (string) ($c['account_sid'] ?? ''), (string) (($c['subdomain'] ?? '') ?: 'api.exotel.com'));
    }

    /** Checks the shape of the keys before anything is sent to Exotel. */
    public static function validate(string $apiKey, string $apiToken, string $accountSid, string $subdomain): void
    {
        if ($apiKey === '' || $apiToken === '') {
            throw new WhatsAppException('Enter the API key and the API token from Settings, API settings in the Exotel dashboard.', null, 422);
        }
        if (! preg_match('/^[A-Za-z0-9_-]{2,64}$/', $accountSid)) {
            throw new WhatsAppException('The account SID is the short name shown as "Account SID" in Settings, API settings of the Exotel dashboard.', null, 422);
        }
        if (! in_array($subdomain, self::SUBDOMAINS, true)) {
            throw new WhatsAppException('Choose the region of your Exotel account: api.exotel.com (Singapore) or api.in.exotel.com (Mumbai).', null, 422);
        }
    }

    public function url(string $path): string
    {
        return 'https://'.$this->subdomain.'/v1/Accounts/'.rawurlencode($this->accountSid).$path;
    }

    /**
     * An ExoPhone of this account (v1 per-number lookup), tried as typed and then in the other usual form
     * (08047112345 or +918047112345). Shared by the SMS channel and phone lines.
     *
     * @return ?array{0: string, 1: array} [the number as Exotel knows it, its details], or null when not in the account
     */
    public function findExophone(string $raw): ?array
    {
        $digits = preg_replace('/\D+/', '', $raw);
        if (strlen($digits) < 6) {
            return null;
        }
        $tries = [str_starts_with(trim($raw), '+') ? '+'.$digits : $digits];
        if (strlen($digits) === 11 && $digits[0] === '0') {
            $tries[] = '+91'.substr($digits, 1);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $tries[] = '0'.substr($digits, 2);
        }
        foreach (array_unique($tries) as $number) {
            $json = $this->get('/IncomingPhoneNumbers/'.rawurlencode($number).'.json', [], true);
            if ($json !== null) {
                return [$number, (array) ($json['IncomingPhoneNumber'] ?? $json['incoming_phone_number'] ?? $json)];
            }
        }

        return null;
    }

    /** @return ?array the JSON answer, or null when Exotel answered 404 and $missingOk */
    public function get(string $path, array $query = [], bool $missingOk = false): ?array
    {
        return $this->call('get', $path, $query, $missingOk);
    }

    /** Exotel takes form fields, like Twilio. */
    public function post(string $path, array $form): array
    {
        return (array) $this->call('post', $path, $form);
    }

    public function call(string $method, string $path, array $data = [], bool $missingOk = false): ?array
    {
        $res = $this->send($method, $path, $data);
        if ($res->status() === 404 && $missingOk) {
            return null;
        }
        if (! $res->successful()) {
            throw new WhatsAppException(self::message($res), null, $res->status() >= 500 ? 502 : 422);
        }

        return (array) $res->json();
    }

    /** The raw answer, for callers that read the status themselves. Address and keys are kept out of errors. */
    public function send(string $method, string $path, array $data = []): Response
    {
        try {
            $req = Http::withBasicAuth($this->apiKey, $this->apiToken)->acceptJson()->timeout(20);
            if ($method !== 'get') {
                $req = $req->asForm();
            }

            return $req->{$method}($this->url($path), $data);
        } catch (ConnectionException) {
            throw new WhatsAppException('Exotel could not be reached. Try again in a moment.', null, 502);
        }
    }

    /** What went wrong, in plain words. Exotel answers {"RestException": {"Status": 400, "Message": "…"}}. */
    public static function message(Response $res): string
    {
        $said = trim((string) ($res->json('RestException.Message') ?? $res->json('message') ?? ''));
        $said = $said === '' ? '' : rtrim($said, '.').'.';

        return match (true) {
            $res->status() === 401 => 'Exotel doesn\'t accept this API key and API token. Copy them again from Settings, API settings in the Exotel dashboard, and check the region.',
            $res->status() === 403 => 'Exotel refused the request: check the account SID, and that this feature is switched on for your Exotel account.'.($said ? ' Exotel says: '.$said : ''),
            $res->status() === 404 => 'Exotel couldn\'t find this in your account: check the account SID and the region.',
            $res->status() === 429 => 'Exotel is receiving too many requests from your account. Try again in a minute.',
            $res->status() >= 500 => 'Exotel had a problem and couldn\'t do this. Try again in a moment.',
            (bool) preg_match('/dlt|template|entity|header|sender/i', $said) => 'Exotel rejected the SMS: '.$said.' Check the DLT entity ID, the template ID and the sender ID: in India the text must match a template approved on the DLT portal.',
            $said !== '' => 'Exotel: '.$said,
            default => 'Exotel rejected the request (error '.$res->status().').',
        };
    }
}
