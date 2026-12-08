<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicMetaController extends PublicApiController
{
    /** GET /public/openapi.json — the OpenAPI 3 document of the connector API (served raw for Swagger UI). */
    public function openapi(): JsonResponse
    {
        $base = rtrim(url('/api/v1/public'), '/');
        $json = file_get_contents(resource_path('openapi/public-connector.json'));
        $spec = json_decode(str_replace('{{BASE_URL}}', $base, $json), true);
        $spec['servers'] = [['url' => $base, 'description' => 'Public connector base URL']];

        return response()->json($spec);
    }

    /** GET /public/connector-test — echoes the authenticated connector context. */
    public function connectorTest(Request $request): JsonResponse
    {
        $token = $this->token($request);

        return ApiResponse::success([
            'token_id' => $token->id,
            'business_id' => $token->business_id,
            'scopes' => $token->scopes,
        ], 'Connector API token is valid.');
    }
}
