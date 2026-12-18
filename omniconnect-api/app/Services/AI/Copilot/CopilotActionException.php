<?php

namespace App\Services\AI\Copilot;

/** A suggested change that can't be prepared or carried out. The message is shown to the person as is. */
class CopilotActionException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
