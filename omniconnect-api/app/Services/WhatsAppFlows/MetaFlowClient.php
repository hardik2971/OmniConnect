<?php

namespace App\Services\WhatsAppFlows;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta WhatsApp Flow API for a business's WABA:
 *   create  POST /{WABA_ID}/flows → upload Flow JSON  POST /{FLOW_ID}/assets (multipart) → publish  POST /{FLOW_ID}/publish
 *   list    GET  /{WABA_ID}/flows (cursor-paginated)        · Flow JSON  GET /{FLOW_ID}/assets → download_url
 *   remove  DELETE /{FLOW_ID} (drafts) or POST /{FLOW_ID}/deprecate (published)
 * Every call throws WhatsAppException (409 when the channel isn't connected).
 */
class MetaFlowClient
{
    public function __construct(private WhatsAppCloudService $cloud) {}

    public static function connected(Business $b): bool
    {
        return (bool) ($b->waba_id && $b->access_token);
    }

    private function wabaId(Business $b): string
    {
        if (! self::connected($b)) {
            throw WhatsAppException::notConnected();
        }

        return (string) $b->waba_id;
    }

    /**
     * Creates, uploads and publishes a flow. Returns ['meta_flow_id', 'status', 'preview_url'].
     * A half-created Meta draft is cleaned up (best-effort) when a later step fails.
     */
    public function provision(Business $b, string $name, array $categories, array $flowJson): array
    {
        $wabaId = $this->wabaId($b);
        $created = $this->friendly(fn () => $this->cloud->graph($b, 'POST', $wabaId.'/flows', [
            'name' => mb_substr($name, 0, 200),
            'categories' => array_values($categories ?: ['OTHER']),
        ]));
        $flowId = (string) ($created['id'] ?? '');
        if ($flowId === '') {
            throw new WhatsAppException('Meta did not return a flow id.', null, 502);
        }

        try {
            $asset = $this->uploadFlowJson($b, $flowId, $flowJson);
            $errors = $asset['validation_errors'] ?? [];
            if (is_array($errors) && $errors) {
                $first = (array) $errors[0];
                throw new WhatsAppException(trim('Flow JSON is invalid: '.($first['error_type'] ?? '').' '.($first['message'] ?? '')), null, 400);
            }
            $this->friendly(fn () => $this->cloud->graph($b, 'POST', $flowId.'/publish'));
        } catch (\Throwable $e) {
            try {
                $this->cloud->graph($b, 'DELETE', $flowId);
            } catch (\Throwable $cleanup) {
                Log::warning('[WhatsAppFlow] Failed to clean up draft flow after error', ['flow' => $flowId, 'error' => $cleanup->getMessage()]);
            }
            throw $e;
        }

        return ['meta_flow_id' => $flowId, 'status' => 'PUBLISHED', 'preview_url' => $this->previewUrl($b, $flowId)];
    }

    private function uploadFlowJson(Business $b, string $flowId, array $flowJson): array
    {
        $json = json_encode(self::objectify($flowJson), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        try {
            $response = Http::withToken($this->cloud->token($b))->acceptJson()->timeout(60)
                ->attach('file', (string) $json, 'flow.json', ['Content-Type' => 'application/json'])
                ->post($this->cloud->baseUrl().'/'.$flowId.'/assets', ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON']);
        } catch (ConnectionException) {
            throw new WhatsAppException('Could not reach WhatsApp. Please try again.', null, 502);
        }
        $data = $response->json();
        $data = is_array($data) ? $data : [];
        if ($response->failed() || isset($data['error'])) {
            throw $this->integrity(WhatsAppException::fromResponse($data, $response->status(), 'WhatsApp rejected the Flow JSON.'));
        }

        return $data;
    }

    /** Best-effort web preview link for a flow (null when Meta doesn't return one). */
    public function previewUrl(Business $b, string $flowId): ?string
    {
        try {
            $res = $this->cloud->graph($b, 'GET', $flowId, ['fields' => 'preview.invalidate(false)']);
            $url = $res['preview']['preview_url'] ?? null;

            return is_string($url) && $url !== '' ? $url : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<int, array{id: string, name: string, status: string, categories?: array}> */
    public function list(Business $b): array
    {
        $path = $this->wabaId($b).'/flows';
        $payload = ['fields' => 'id,name,status,categories,updated_at', 'limit' => 100];
        $flows = [];
        $guard = 0;
        while ($path && $guard++ < 50) {
            $data = $this->cloud->graph($b, 'GET', $path, $payload);
            foreach ((array) ($data['data'] ?? []) as $flow) {
                if (! empty($flow['id']) && ! empty($flow['name'])) {
                    $flows[] = ['id' => (string) $flow['id'], 'name' => (string) $flow['name'], 'status' => (string) ($flow['status'] ?? 'DRAFT'), 'categories' => (array) ($flow['categories'] ?? [])];
                }
            }
            $path = $data['paging']['next'] ?? null; // absolute URL, already carries the query
            $payload = [];
        }

        return $flows;
    }

    /** Downloads a flow's Flow JSON (the FLOW_JSON asset); null when missing or unreadable. */
    public function fetchFlowJson(Business $b, string $metaFlowId): ?array
    {
        try {
            $assets = $this->cloud->graph($b, 'GET', $metaFlowId.'/assets');
            foreach ((array) ($assets['data'] ?? []) as $asset) {
                if (($asset['asset_type'] ?? null) === 'FLOW_JSON' && ! empty($asset['download_url'])) {
                    // Pre-signed CDN link — no Authorization header.
                    $res = Http::timeout(30)->get($asset['download_url']);
                    $json = $res->successful() ? $res->json() : null;

                    return is_array($json) ? $json : null;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppFlow] Could not fetch Flow JSON', ['flow' => $metaFlowId, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Removes a flow from Meta: drafts are DELETEd, published flows deprecated (Meta forbids deleting them).
     * A flow that's already gone / deprecated counts as removed.
     *
     * @return array{ok: bool, mode?: string, message?: string}
     */
    public function remove(Business $b, string $metaFlowId): array
    {
        try {
            $this->cloud->graph($b, 'DELETE', $metaFlowId);

            return ['ok' => true, 'mode' => 'deleted'];
        } catch (WhatsAppException $e) {
            if ($e->status === 409) {
                throw $e;
            }
        }

        try {
            $this->cloud->graph($b, 'POST', $metaFlowId.'/deprecate');

            return ['ok' => true, 'mode' => 'deprecated'];
        } catch (WhatsAppException $deprecateError) {
            try {
                $probe = $this->cloud->graph($b, 'GET', $metaFlowId, ['fields' => 'id,status']);
                if (($probe['status'] ?? null) === 'DEPRECATED') {
                    return ['ok' => true, 'mode' => 'already_gone'];
                }
            } catch (WhatsAppException $getError) {
                if (preg_match('/does not exist|unsupported get request|missing permissions/i', $getError->getMessage())) {
                    return ['ok' => true, 'mode' => 'already_gone'];
                }
            }

            return ['ok' => false, 'message' => $deprecateError->getMessage() ?: 'Meta rejected the flow deletion.'];
        }
    }

    private function friendly(callable $call): array
    {
        try {
            return $call();
        } catch (WhatsAppException $e) {
            throw $this->integrity($e);
        }
    }

    /** "Blocked by Integrity" (code 139000 / subcode 4233020) means the Meta business isn't verified yet. */
    private function integrity(WhatsAppException $e): WhatsAppException
    {
        if ($e->metaCode === 139000 || $e->metaSubcode === 4233020 || preg_match('/integrity/i', $e->getMessage())) {
            return new WhatsAppException(
                'Your Meta business must be verified before you can publish WhatsApp Flows. Complete Business Verification in Meta Business Manager, then publish again.',
                $e->metaCode, $e->status, $e->metaSubcode, $e->error,
            );
        }

        return $e;
    }

    /** JSON objects that decode to [] when empty (screen `data`, action `payload`) must go back to Meta as {}. */
    public static function objectify(mixed $value, ?string $key = null): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if ($value === [] && in_array($key, ['data', 'payload'], true)) {
            return new \stdClass;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::objectify($v, is_string($k) ? $k : null);
        }

        return $out;
    }
}
