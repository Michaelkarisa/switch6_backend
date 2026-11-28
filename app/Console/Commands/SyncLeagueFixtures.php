<?php

namespace App\Console\Commands;

use App\Services\LeagueFixtureService;
use Illuminate\Console\Command;

/** Safety net: re-averages every league fixture from its completed broadcaster matches (goals can be corrected after full time). */
class SyncLeagueFixtures extends Command
{
    protected $signature = 'leagues:sync-fixtures';
    protected $description = 'Recalculate league fixture scores from the linked broadcaster matches.';

    public function handle(LeagueFixtureService $fixtures): int
    {
        $this->info('Fixtures synced: ' . $fixtures->syncAll());

        return self::SUCCESS;
    }
}
