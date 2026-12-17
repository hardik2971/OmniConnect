<?php

namespace App\Services\Connectors\Crm;

use App\Services\Connectors\ConnectorException;

/** The CRM refused a permission the connection was made without: signing in again grants it. */
class ReconnectRequired extends ConnectorException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 409);
    }
}
