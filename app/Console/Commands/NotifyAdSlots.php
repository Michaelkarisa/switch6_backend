<?php

namespace App\Console\Commands;

use App\Services\AdSlotNoticeService;
use Illuminate\Console\Command;

/** Tells eligible advertisers when ad slots open, and when they are closing (7 days, today, 4 hours). */
class NotifyAdSlots extends Command
{
    protected $signature = 'ads:notify-slots';
    protected $description = 'Notify eligible advertisers that match/league ad slots are open or closing soon.';

    public function handle(AdSlotNoticeService $notices): int
    {
        $r = $notices->run();
        $this->info("Matches: {$r['matches']}, leagues: {$r['leagues']}, notifications sent: {$r['notified']}");

        return self::SUCCESS;
    }
}
