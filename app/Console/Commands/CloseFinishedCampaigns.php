<?php

namespace App\Console\Commands;

use App\Services\AdCampaignLifecycleService;
use Illuminate\Console\Command;

class CloseFinishedCampaigns extends Command
{
    protected $signature = 'ads:close-finished-campaigns';

    protected $description = 'Expire general campaigns that reached their match count and complete league campaigns whose season has ended.';

    public function handle(AdCampaignLifecycleService $lifecycle): int
    {
        $r = $lifecycle->closeFinished();

        $this->info("General campaigns expired: {$r['general_expired']}");
        $this->info("League bids completed: {$r['league_bids_completed']}, league campaigns expired: {$r['league_ads_expired']}");

        return self::SUCCESS;
    }
}
