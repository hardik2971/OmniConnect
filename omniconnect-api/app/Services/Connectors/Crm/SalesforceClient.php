<?php

namespace App\Services\Connectors\Crm;

use App\Models\ConnectedAccount;
use App\Services\Connectors\ConnectorException;
use Illuminate\Http\Client\Response;

class SalesforceClient extends CrmClient
{
    public const VERSION = 'v62.0';

    private const API = '/services/data/'.self::VERSION;

    public function page(ConnectedAccount $a, ?string $cursor): array
    {
        $data = $this->ok($cursor && str_starts_with($cursor, '/services/data/')
            ? $this->call($a, 'GET', $cursor)
            : $this->call($a, 'GET', self::API.'/query', ['query' => ['q' => 'SELECT Id, Name, Phone, MobilePhone, Email FROM Contact ORDER BY Id'], 'headers' => ['Sforce-Query-Options' => 'batchSize=200']]));

        return [array_map(fn ($r) => ['id' => $r['Id'], 'name' => (string) ($r['Name'] ?? ''), 'phone' => ($r['MobilePhone'] ?? null) ?: ($r['Phone'] ?? null), 'email' => $r['Email'] ?? null], $data['records'] ?? []),
            $data['nextRecordsUrl'] ?? null];
    }

    public function find(ConnectedAccount $a, string $phone, ?string $email): ?string
    {
        foreach (array_filter(['PHONE' => $phone, 'EMAIL' => $email]) as $in => $value) {
            $data = $this->ok($this->call($a, 'POST', self::API.'/parameterizedSearch', ['json' => [
                'q' => $value, 'in' => $in, 'sobjects' => [['name' => 'Contact', 'fields' => ['Id'], 'limit' => 1]],
            ]]));
            if ($id = $data['searchRecords'][0]['Id'] ?? null) {
                return $id;
            }
        }

        return null;
    }

    public function create(ConnectedAccount $a, array $fields): string
    {
        return (string) $this->ok($this->call($a, 'POST', self::API.'/sobjects/Contact', ['json' => $fields]))['id'];
    }

    public function update(ConnectedAccount $a, string $id, array $fields): bool
    {
        $res = $this->call($a, 'PATCH', self::API.'/sobjects/Contact/'.rawurlencode($id), ['json' => $fields]);
        if ($res->status() === 404) {
            return false;
        }
        $this->ok($res);

        return true;
    }

    private function ok(Response $res): array
    {
        if (! $res->successful()) {
            throw new ConnectorException('Salesforce: '.($res->json('0.message') ?? 'the request failed ('.$res->status().').'), 422);
        }

        return $res->json() ?? [];
    }
}
