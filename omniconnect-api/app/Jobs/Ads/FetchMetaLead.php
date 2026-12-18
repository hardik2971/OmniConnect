<?php

namespace App\Jobs\Ads;

use App\Models\MetaLeadForm;
use App\Services\Ads\MetaLeadFormService;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Reads one new Instant Form lead from Meta after the Page webhook said it arrived. */
class FetchMetaLead implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public string $businessId, public string $formId, public string $leadgenId) {}

    public function handle(MetaLeadFormService $forms): void
    {
        Tenant::run($this->businessId, function () use ($forms) {
            if ($form = MetaLeadForm::find($this->formId)) {
                $forms->fetch($form, $this->leadgenId);
            }
        });
    }
}
