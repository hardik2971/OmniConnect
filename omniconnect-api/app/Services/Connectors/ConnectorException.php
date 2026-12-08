<?php

namespace App\Services\Connectors;

/** A connector (Google / HubSpot) failure with an HTTP status suitable for the API envelope. */
class ConnectorException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}
