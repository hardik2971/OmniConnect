<?php

namespace App\Services\Shopify;

/**
 * A Shopify failure whose message is safe to show the merchant. `status` is the HTTP status
 * to answer with (400 by default, 501 when the integration isn't configured); `upstreamStatus`
 * is the Shopify Admin API status when the failure came from a request (401 = token revoked).
 */
class ShopifyException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 400, public ?int $upstreamStatus = null)
    {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self('Shopify is not configured.', 501);
    }
}
