<?php

namespace App\Console\Commands;

use App\Services\FacebookViewsService;
use Illuminate\Console\Command;

class PollFacebookViews extends Command
{
    protected $signature   = 'facebook:poll-views';
    protected $description = 'Store live viewer counts for matches streaming to a connected Facebook Page, and final totals for ended ones.';

    public function handle(FacebookViewsService $service): int
    {
        $live  = $service->pollLiveMatches();
        $final = $service->finalizeEnded();
        $this->info("Stored {$live} live sample(s) and {$final} final total(s).");

        return self::SUCCESS;
    }
}
