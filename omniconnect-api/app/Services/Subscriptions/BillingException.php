<?php

namespace App\Services\Subscriptions;

/** A billing failure whose message is safe to show the customer as-is. `data` goes in the envelope's data. */
class BillingException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly ?array $data = null)
    {
        parent::__construct($message);
    }
}
