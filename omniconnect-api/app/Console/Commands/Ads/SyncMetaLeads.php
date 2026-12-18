<?php

namespace App\Console\Commands\Ads;

use App\Models\MetaLeadForm;
use App\Services\Ads\MetaLeadFormService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Backstop for the leadgen webhook: fetches new leads of every Instant Form in use. */
class SyncMetaLeads extends Command
{
    protected $signature = 'ads:sync-leads';

    protected $description = 'Fetch new Meta Instant Form leads of the forms in use';

    public function handle(MetaLeadFormService $forms): int
    {
        MetaLeadForm::withoutGlobalScopes()->orderBy('leads_synced_at')->limit(500)->get()->each(function (MetaLeadForm $f) use ($forms) {
            // A form whose workspace lost its Facebook sign-in keeps its error until someone signs in again.
            Tenant::run($f->business_id, fn () => rescue(fn () => $forms->sync(MetaLeadForm::findOrFail($f->id)), null, report: false));
        });

        return self::SUCCESS;
    }
}
