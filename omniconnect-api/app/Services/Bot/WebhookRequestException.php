<?php

namespace App\Services\Bot;

/** A webhook request we refused to send or could not build. The message is safe to show the user. */
class WebhookRequestException extends \RuntimeException
{
}
