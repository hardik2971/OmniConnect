<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Models\HubspotConnection;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\Crm\CrmFieldMapping;
use App\Services\Connectors\Crm\ReconnectRequired;
use App\Services\Connectors\OAuthAccountService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Map & sync": which contact field goes to which HubSpot, Salesforce or Zoho CRM field. */
class CrmFieldMappingController extends Controller
{
    public function __construct(private CrmFieldMapping $mapping, private OAuthAccountService $accounts) {}

    public function show(string $provider): JsonResponse
    {
        return $this->run(function () use ($provider) {
            $this->connectedOrFail($provider);
            $fields = [];
            $error = null;
            $reconnect = false;
            try {
                $fields = $this->mapping->fields($provider);
            } catch (ReconnectRequired $e) {
                [$error, $reconnect] = [$e->getMessage(), true];
            } catch (ConnectorException $e) {
                $error = $e->getMessage();
            }

            return ApiResponse::success($this->format($provider, $this->mapping->stored($provider)) + [
                'our_fields' => $this->mapping->sources(), 'crm_fields' => $fields, 'fields_error' => $error, 'needs_reconnect' => $reconnect,
            ]);
        });
    }

    /** mapping: [{source, target}], or null to go back to the built-in matching. */
    public function update(Request $request, string $provider): JsonResponse
    {
        $data = $request->validate([
            'mapping' => ['present', 'nullable', 'array', 'max:50'],
            'mapping.*.source' => ['required', 'string', 'max:255'],
            'mapping.*.target' => ['required', 'string', 'max:255'],
        ]);

        return $this->run(function () use ($provider, $data) {
            $this->connectedOrFail($provider);

            return ApiResponse::success($this->format($provider, $this->mapping->save($provider, $data['mapping'])), 'Field mapping saved');
        });
    }

    private function format(string $provider, ?array $stored): array
    {
        return ['provider' => $provider, 'is_default' => $stored === null, 'mapping' => CrmFieldMapping::current($provider, $stored),
            'default_mapping' => CrmFieldMapping::DEFAULTS[$provider], 'identity_fields' => CrmFieldMapping::IDENTITY[$provider]];
    }

    private function connectedOrFail(string $provider): void
    {
        if ($provider === CrmFieldMapping::HUBSPOT) {
            HubspotConnection::query()->exists() || throw new ConnectorException('HubSpot is not connected.', 409);
        } else {
            $this->accounts->accountOrFail($provider);
        }
    }

    private function run(callable $do): JsonResponse
    {
        try {
            return $do();
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
    }
}
