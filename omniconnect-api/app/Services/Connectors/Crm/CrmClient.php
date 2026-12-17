<?php

namespace App\Services\Connectors\Crm;

use App\Models\ConnectedAccount;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\OAuthAccountService;
use Illuminate\Http\Client\Response;

/** The few things we need from a CRM. Rows read use: name, phone, email; records written are already in the CRM's field names. */
abstract class CrmClient
{
    public function __construct(protected OAuthAccountService $accounts) {}

    /** @return array{0: array<int, array{id: string, name: string, phone: ?string, email: ?string}>, 1: ?string} [rows, next cursor] */
    abstract public function page(ConnectedAccount $a, ?string $cursor): array;

    /** The id of the record with this number, or else this e-mail address. */
    abstract public function find(ConnectedAccount $a, string $phone, ?string $email): ?string;

    /** @param  array<string, string>  $fields  the CRM record, named as the CRM names its fields (see CrmFieldMapping::record) */
    abstract public function create(ConnectedAccount $a, array $fields): string;

    /** @return bool false when the record no longer exists */
    abstract public function update(ConnectedAccount $a, string $id, array $fields): bool;

    protected function call(ConnectedAccount $a, string $method, string $path, array $options = []): Response
    {
        $res = $this->accounts->request($a, $method, $a->base_url.$path, $options);
        if ($res->status() === 401) {
            throw new ConnectorException('The sign-in has ended. Connect the account again.', 409);
        }

        return $res;
    }

    /** @return array{0: string, 1: string} [first names, last name]; both CRMs insist on a last name */
    public static function names(string $name): array
    {
        $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        $last = array_pop($words) ?? 'Unknown';

        return [mb_substr(implode(' ', $words), 0, 40), mb_substr($last, 0, 80)];
    }
}
