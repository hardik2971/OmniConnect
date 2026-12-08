<?php

namespace App\Exceptions;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/** An optional integration (AI, push, social sign-in…) is not configured or failed upstream. */
class ServiceUnavailableException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 503)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->getMessage(), $this->status);
    }
}
