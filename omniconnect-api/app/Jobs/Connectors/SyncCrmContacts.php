<?php

namespace App\Jobs\Connectors;

use App\Models\ConnectedAccount;
use App\Models\Contact;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\Crm\CrmSyncService;
use App\Services\Connectors\OAuthAccountService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** "Sync now": one page of their contacts, then ours in small groups, so no run holds a worker for long. */
class SyncCrmContacts implements ShouldQueue
{
    use Queueable;

    /** Each contact can need two or three requests. */
    private const EXPORT_SIZE = 20;

    public int $tries = 2;

    public int $timeout = 85;

    public array $backoff = [30];

    public function __construct(public string $businessId, public string $provider, public int $run, public string $phase = 'import', public ?string $cursor = null) {}

    public function handle(OAuthAccountService $accounts, CrmSyncService $sync): void
    {
        Tenant::run($this->businessId, function () use ($accounts, $sync) {
            if (! $a = $this->current($accounts)) {
                return;
            }
            $count = $a->settings['sync'] + ['imported' => 0, 'exported' => 0, 'skipped' => 0, 'failed' => 0];
            $started = microtime(true);
            if ($this->phase === 'import') {
                [$rows, $next] = CrmSyncService::client($this->provider)->page($a, $this->cursor);
                foreach ($rows as $row) {
                    $this->count($count, fn () => $sync->import($a, $row));
                }
                $follow = $next ? ['import', $next] : ['export', null];
            } else {
                $contacts = Contact::query()->when($this->cursor, fn ($q, $id) => $q->where('id', '>', $id))->orderBy('id')->limit(self::EXPORT_SIZE)->get();
                $last = $this->cursor;
                foreach ($contacts as $contact) {
                    if (microtime(true) - $started > 45) {
                        break;
                    }
                    $this->count($count, fn () => $sync->export($a, $contact));
                    $last = $contact->id;
                }
                $follow = $contacts->isEmpty() ? null : ['export', $last];
            }
            $sync->report($a, array_intersect_key($count, array_flip(['imported', 'exported', 'skipped', 'failed'])) + ($follow ? [] : ['status' => 'idle']));
            if ($follow) {
                self::dispatch($this->businessId, $this->provider, $this->run, ...$follow);
            } else {
                $a->update(['last_synced_at' => now(), 'last_error' => null]);
            }
        });
    }

    private function count(array &$count, callable $do): void
    {
        try {
            $count[$do()]++;
        } catch (ConnectorException $e) {
            if ($e->status !== 422) {
                throw $e; // signed out or unreachable: every further contact would fail too
            }
            $count['failed']++;
            Log::info('[crm] contact not synced', ['provider' => $this->provider, 'error' => $e->getMessage()]);
        }
    }

    private function current(OAuthAccountService $accounts): ?ConnectedAccount
    {
        $a = $accounts->account($this->provider);

        return $a && ($a->settings['sync']['status'] ?? '') === 'running' && ($a->settings['sync']['run'] ?? 0) === $this->run ? $a : null;
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->businessId, function () use ($e) {
            if ($a = $this->current(app(OAuthAccountService::class))) {
                app(CrmSyncService::class)->report($a, ['status' => 'failed',
                    'error' => $e instanceof ConnectorException ? mb_substr($e->getMessage(), 0, 500) : 'The sync stopped before it finished. Try again.']);
            }
        });
    }
}
