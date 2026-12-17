<?php

namespace App\Services\Shopify;

/** Shopify asked us to slow down (HTTP 429 or a THROTTLED GraphQL error). Retry after $retryAfter seconds. */
class ShopifyThrottled extends ShopifyException
{
    public function __construct(public int $retryAfter = 2)
    {
        parent::__construct('Shopify is busy. Try again in a moment.', 429, 429);
    }
}
