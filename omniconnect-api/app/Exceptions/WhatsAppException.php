<?php

namespace App\Exceptions;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * A Meta Graph API failure (or the channel not being connected). Renders as a clean 4xx/5xx envelope
 * when it escapes a controller. `metaCode` / `metaSubcode` carry Meta's error.code / error_subcode.
 */
class WhatsAppException extends \RuntimeException
{
    public function __construct(
        string $message,
        public ?int $metaCode = null,
        public int $status = 400,
        public ?int $metaSubcode = null,
        public array $error = [],
    ) {
        parent::__construct($message, $metaCode ?? 0);
    }

    /** Builds the exception from a Graph error body `{ error: { message, code, error_subcode, error_data, fbtrace_id } }`. */
    public static function fromResponse(array $body, int $httpStatus, string $fallback = 'WhatsApp rejected the request.'): self
    {
        $error = (array) ($body['error'] ?? []);
        $message = $error['error_user_msg'] ?? ($error['error_data']['details'] ?? null) ?? ($error['message'] ?? null) ?? $fallback;
        if (! empty($error['fbtrace_id'])) {
            $message .= ' (Meta trace id: '.$error['fbtrace_id'].')';
        }

        return new self(
            $message,
            isset($error['code']) ? (int) $error['code'] : null,
            $httpStatus >= 500 ? 502 : 400,
            isset($error['error_subcode']) ? (int) $error['error_subcode'] : null,
            $error,
        );
    }

    public static function notConnected(): self
    {
        return new self('Your WhatsApp number is not connected. Connect it from Settings → Channel first.', null, 409);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->getMessage(), $this->status, ['meta_code' => $this->metaCode]);
    }
}
