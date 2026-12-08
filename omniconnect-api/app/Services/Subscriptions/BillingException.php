<?php

namespace App\Services\Subscriptions;

/** A billing failure whose message is safe to show the customer as-is. */
class BillingException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
