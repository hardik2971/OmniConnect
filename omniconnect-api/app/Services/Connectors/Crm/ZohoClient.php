<?php

namespace App\Services\Connectors\Crm;

use App\Models\ConnectedAccount;
use App\Services\Connectors\ConnectorException;
use Illuminate\Http\Client\Response;

class ZohoClient extends CrmClient
{
    private const API = '/crm/v6/Contacts';

    public function page(ConnectedAccount $a, ?string $cursor): array
    {
        $data = $this->ok($this->call($a, 'GET', self::API, ['query' => array_filter(['fields' => 'Full_Name,Phone,Mobile,Email', 'per_page' => 200, 'page_token' => $cursor])]));

        return [array_map(fn ($r) => ['id' => (string) $r['id'], 'name' => (string) ($r['Full_Name'] ?? ''), 'phone' => ($r['Mobile'] ?? null) ?: ($r['Phone'] ?? null), 'email' => $r['Email'] ?? null], $data['data'] ?? []),
            ! empty($data['info']['more_records']) ? ($data['info']['next_page_token'] ?? null) : null];
    }

    public function find(ConnectedAccount $a, string $phone, ?string $email): ?string
    {
        foreach (array_filter([['phone', $phone], ['email', $email]], fn ($x) => (string) $x[1] !== '') as [$by, $value]) {
            $data = $this->ok($this->call($a, 'GET', self::API.'/search', ['query' => [$by => $value, 'fields' => 'id', 'per_page' => 1]]));
            if ($id = $data['data'][0]['id'] ?? null) {
                return (string) $id;
            }
        }

        return null;
    }

    public function create(ConnectedAccount $a, array $fields): string
    {
        return (string) $this->saved($this->call($a, 'POST', self::API, ['json' => ['data' => [$this->record($fields)]]]))['id'];
    }

    public function update(ConnectedAccount $a, string $id, array $fields): bool
    {
        $res = $this->call($a, 'PUT', self::API.'/'.rawurlencode($id), ['json' => ['data' => [$this->record($fields)]]]);
        if ($res->status() === 404 || $res->json('data.0.code') === 'INVALID_DATA' && $res->json('data.0.details.api_name') === 'id') {
            return false;
        }
        $this->saved($res);

        return true;
    }

    private function record(array $f): array
    {
        [$first, $last] = self::names($f['name']);

        return array_filter(['First_Name' => $first, 'Last_Name' => $last, 'Mobile' => $f['phone'], 'Email' => $f['email']], fn ($v) => $v !== null && $v !== '');
    }

    /** Zoho reports each record's own result inside a successful answer. */
    private function saved(Response $res): array
    {
        $row = $this->ok($res)['data'][0] ?? [];
        if (($row['code'] ?? '') !== 'SUCCESS') {
            throw new ConnectorException('Zoho CRM: '.($row['message'] ?? 'the contact was not saved.'), 422);
        }

        return $row['details'];
    }

    /** 204 means "nothing found". */
    private function ok(Response $res): array
    {
        if (! $res->successful()) {
            throw new ConnectorException('Zoho CRM: '.($res->json('message') ?? $res->json('data.0.message') ?? 'the request failed ('.$res->status().').'), 422);
        }

        return $res->json() ?? [];
    }
}
