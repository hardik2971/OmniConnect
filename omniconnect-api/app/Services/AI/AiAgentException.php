<?php

namespace App\Services\AI;

/** An AI feature failure the caller should render as an error envelope with $status. */
class AiAgentException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
