<?php

namespace App\Exceptions;

/**
 * The workspace's own AI key failed (rejected, out of credit, unknown model…). Never retried on the
 * platform's key: the workspace sees why and fixes it in Settings → AI providers.
 */
class AiProviderKeyException extends ServiceUnavailableException
{
    public function __construct(string $message, int $status = 502, public ?string $provider = null)
    {
        parent::__construct($message, $status);
    }
}
