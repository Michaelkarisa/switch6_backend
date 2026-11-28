<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Revenue split for matches where PAID ads (not the broadcaster's own self ads) finished playing.
 * 50% goes to the broadcaster who owns the match, 50% to the platform.
 */
class MatchAdRevenueSeeder extends Seeder
{
    public function run(): void
    {
        $slots = DB::table('ad_events as e')
            ->join('advertisements as a', 'a.id', '=', 'e.advertisement_id')
            ->join('matches as m', 'm.id', '=', 'e.match_id')
            ->where('e.event_type', 'completed')->where('a.campaign_type', '!=', 'self')
            ->whereNotNull('e.period')
            ->select('e.match_id', 'e.period', 'm.author_id')
            ->distinct()->get();

        $rows = [];
        foreach ($slots as $s) {
            $gross = random_int(15, 150) * 100;
            $share = (int) round($gross * 0.5);
            $rows[] = [
                'id' => (string) Str::uuid(), 'match_id' => $s->match_id, 'broadcaster_id' => $s->author_id,
                'period' => $s->period, 'gross_amount' => $gross, 'broadcaster_amount' => $share,
                'platform_amount' => $gross - $share, 'share_percent' => 50, 'currency' => 'KES',
                'created_at' => now(), 'updated_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('match_ad_revenues')->insert($chunk);
        }
    }
}
