<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\MakesSeedPayments;
use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * League sponsorship. Only advertisers a finance admin has approved as league sponsors can bid; every bid is
 * at least KES 50,000. The first league's auction has closed (top bids hold ranked slots); the others are
 * still open (pending).
 */
class LeagueBidSeeder extends Seeder
{
    use PicksSeedUsers, MakesSeedPayments;

    public function run(): void
    {
        $sponsors = DB::table('advertiser_profiles')->where('vetting_status', 'approved')->whereNotNull('league_sponsor_approved_at')->get();
        $leagues  = DB::table('leagues')->pluck('id')->all();
        if ($sponsors->isEmpty() || ! $leagues) {
            return;
        }

        $planned = [];
        foreach ($leagues as $i => $leagueId) {
            $closed = $i === 0;
            foreach (['before_match', 'first_half', 'halftime', 'second_half', 'fulltime'] as $period) {
                $bidders = $sponsors->shuffle()->take(random_int(1, $sponsors->count()))->values();
                $amount  = 50000;
                $row     = [];
                foreach ($bidders as $p) {
                    $amount += random_int(0, 6) * 5000;
                    $row[] = ['user' => $p->user_id, 'category' => $p->category, 'league' => $leagueId, 'period' => $period, 'amount' => $amount];
                    $amount += 1;                                   // strictly higher than the last
                }
                usort($row, fn ($a, $b) => $b['amount'] <=> $a['amount']);
                foreach ($row as $rank => $b) {
                    $planned[] = $b + ['status' => $closed ? 'won' : 'pending', 'rank' => $closed ? $rank + 1 : null];
                }
            }
        }

        $ads = $payments = [];
        foreach (collect($planned)->groupBy('user') as $userId => $bids) {
            $total  = (int) $bids->sum('amount');
            $adId   = (string) Str::uuid();
            DB::table('advertisements')->insert([
                'id' => $adId, 'user_id' => $userId, 'campaign_type' => 'league', 'broadcaster_id' => null,
                'slug' => 'league-' . Str::lower(Str::random(8)), 'title' => 'League sponsorship ' . strtoupper(Str::random(4)),
                'file_type' => 'image', 'ad_format' => 'image', 'width' => 640, 'height' => 1080,
                'file_path' => 'ads/league-' . Str::lower(Str::random(6)) . '.png', 'duration' => 10, 'price' => $total,
                'status' => 'active', 'content_category' => $bids[0]['category'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ads[$userId]      = $adId;
            $payments[$userId] = $this->makePayment($userId, $total, 'advertisement');
        }

        $rows = collect($planned)->map(fn ($b) => [
            'id' => (string) Str::uuid(), 'league_id' => $b['league'], 'advertisement_id' => $ads[$b['user']],
            'user_id' => $b['user'], 'payment_id' => $payments[$b['user']], 'period' => $b['period'],
            'slot_rank' => $b['rank'], 'status' => $b['status'], 'amount' => $b['amount'], 'currency' => 'KES',
            'created_at' => now()->subDays(random_int(0, 10)), 'updated_at' => now(),
        ])->all();

        DB::table('league_bids')->insert($rows);
    }
}
