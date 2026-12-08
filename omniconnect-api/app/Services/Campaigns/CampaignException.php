<?php

namespace App\Services\Campaigns;

/** A business-rule failure in the campaigns domain, rendered by controllers as an error envelope. */
class CampaignException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
