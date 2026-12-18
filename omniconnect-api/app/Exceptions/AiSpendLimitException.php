<?php

namespace App\Exceptions;

/**
 * The workspace reached a spending limit it set for its own AI keys (Settings → AI providers → Safeguards).
 * No provider call is made; the feature shows this message instead.
 */
class AiSpendLimitException extends AiProviderKeyException
{
    public function __construct(string $message, ?string $provider = null)
    {
        parent::__construct($message, 429, $provider);
    }
}
