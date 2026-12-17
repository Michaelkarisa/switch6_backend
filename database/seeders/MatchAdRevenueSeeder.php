<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Revenue split for matches where PAID ads (not the broadcaster's own self ads) played, read from stream events.
 * 50% goes to the broadcaster who owns the match, 50% to the platform. Runs after StreamSeeder.
 */
class MatchAdRevenueSeeder extends Seeder
{
    public function run(): void
    {
        $paidAds = DB::table('advertisements')->where('campaign_type', '!=', 'self')->pluck('id')->flip();
        $authors = DB::table('matches')->pluck('author_id', 'id');

        $slots = [];
        foreach (DB::table('stream_events')->where('type', 'ad')->whereNotNull('match_id')->get(['match_id', 'payload']) as $e) {
            $p = json_decode($e->payload, true) ?: [];
            if (isset($paidAds[$p['advertisement_id'] ?? '']) && ! empty($p['period'])) {
                $slots[$e->match_id . '|' . $p['period']] = [$e->match_id, $p['period']];
            }
        }

        $rows = [];
        foreach ($slots as [$matchId, $period]) {
            $gross = random_int(15, 150) * 100;
            $share = (int) round($gross * 0.5);
            $rows[] = [
                'id' => (string) Str::uuid(), 'match_id' => $matchId, 'broadcaster_id' => $authors[$matchId] ?? null,
                'period' => $period, 'gross_amount' => $gross, 'broadcaster_amount' => $share,
                'platform_amount' => $gross - $share, 'share_percent' => 50, 'currency' => 'KES',
                'created_at' => now(), 'updated_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('match_ad_revenues')->insert($chunk);
        }
    }
}
