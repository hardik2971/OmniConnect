<?php

namespace App\Services\Rules;

/** A rule operation the caller should see as a 4xx envelope (status + optional error code). */
class RuleException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}
