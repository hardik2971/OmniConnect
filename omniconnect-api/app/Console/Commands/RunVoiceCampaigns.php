<?php

namespace App\Console\Commands;

use App\Models\VoiceCampaign;
use App\Services\Phone\VoiceCampaignService;
use App\Support\Tenant;
use Illuminate\Console\Command;

class RunVoiceCampaigns extends Command
{
    protected $signature = 'voice:run-campaigns';

    protected $description = 'Start due voice campaigns and place the next calls of running ones';

    public function handle(): int
    {
        VoiceCampaign::withoutGlobalScopes()->whereIn('status', ['scheduled', 'running'])
            ->where(fn ($q) => $q->where('status', 'running')->orWhereNull('scheduled_at')->orWhere('scheduled_at', '<=', now()))
            ->get(['id', 'business_id'])->each(function ($row) {
                try {
                    Tenant::run($row->business_id, function () use ($row) {
                        if ($c = VoiceCampaign::with(['bot', 'line'])->find($row->id)) {
                            app(VoiceCampaignService::class)->tick($c);
                        }
                    });
                } catch (\Throwable $e) {
                    report($e); // one broken campaign never stops the others
                }
            });

        return self::SUCCESS;
    }
}
