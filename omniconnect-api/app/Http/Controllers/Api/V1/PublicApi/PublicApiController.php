<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\ConnectorApiToken;
use App\Models\User;
use Illuminate\Http\Request;

/** Base for /api/v1/public controllers: request context set by AuthenticateConnectorToken. */
abstract class PublicApiController extends Controller
{
    protected function token(Request $request): ConnectorApiToken
    {
        return $request->attributes->get('connector_token');
    }

    protected function business(Request $request): Business
    {
        return $request->attributes->get('business');
    }

    /** No user is logged in on a connector request: actions are attributed to the token's creator. */
    protected function actor(Request $request): ?User
    {
        $id = $this->token($request)->created_by;

        return $id ? User::find($id) : null;
    }

    /** `limit` (reference) or `per_page`, default 20, max 100. */
    protected function perPage(Request $request, int $default = 20): int
    {
        return min(max((int) $request->query('per_page', $request->query('limit', $default)), 1), 100);
    }

    protected static function boolParam(mixed $v): ?bool
    {
        return match (is_string($v) ? strtolower($v) : $v) {
            true, 'true', '1', 1 => true,
            false, 'false', '0', 0 => false,
            default => null,
        };
    }
}
