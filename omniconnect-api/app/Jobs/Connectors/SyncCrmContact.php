<?php

namespace App\Jobs\Connectors;

use App\Models\Contact;
use App\Services\Connectors\Crm\CrmSyncService;
use App\Services\Connectors\OAuthAccountService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one new or changed contact to Salesforce or Zoho CRM. */
class SyncCrmContact implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    public array $backoff = [60, 600];

    public function __construct(public string $businessId, public string $provider, public string $contactId) {}

    public function handle(OAuthAccountService $accounts, CrmSyncService $sync): void
    {
        Tenant::run($this->businessId, function () use ($accounts, $sync) {
            $account = $accounts->account($this->provider);
            $contact = Contact::find($this->contactId);
            if (! $account || ! $contact) {
                return;
            }
            try {
                $sync->export($account, $contact);
                if ($account->last_error) {
                    $account->update(['last_error' => null]);
                }
            } catch (\Throwable $e) {
                $account->update(['last_error' => mb_substr($e->getMessage(), 0, 1000)]);
                throw $e;
            }
        });
    }
}
