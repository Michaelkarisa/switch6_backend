<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\MakesSeedPayments;
use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Per-match slot auctions. Only advertisers bid (never broadcasters). Each (match, period) has 2-6 bidders
 * with rising amounts (minimum KES 5,000). Finished and live matches are already resolved: the top five
 * bids won ranked slots, the rest lost. Scheduled matches still have pending bids. Each advertiser pays
 * once for the sum of their bids and their bid ad is a side image (bid slots never take video, and advertisers have no banners).
 */
class MatchBidSeeder extends Seeder
{
    use PicksSeedUsers, MakesSeedPayments;

    public function run(): void
    {
        $profiles = DB::table('advertiser_profiles')->where('vetting_status', 'approved')->get()
            ->filter(fn ($p) => $p->category !== 'betting' || $p->license_verified_at)   // an unlicensed betting advertiser can't bid
            ->values();
        if ($profiles->count() < 2) {
            return;
        }

        $planned = [];
        foreach (DB::table('matches')->whereIn('status', ['scheduled', 'live', 'completed'])->get(['id', 'status']) as $m) {
            foreach (collect(['before_match', 'first_half', 'halftime', 'second_half', 'fulltime'])->shuffle()->take(2) as $period) {
                $bidders = $profiles->shuffle()->take(random_int(2, min(6, $profiles->count())))->values();
                $amount  = (int) config("ads.bid_base_prices.{$period}", 5000);   // in-match periods start higher
                $row     = [];
                foreach ($bidders as $p) {
                    $amount += random_int(1, 6) * 500;          // each bid beats the previous one
                    $row[] = ['user' => $p->user_id, 'category' => $p->category, 'match' => $m->id, 'period' => $period, 'amount' => $amount];
                }
                $resolved = $m->status !== 'scheduled';
                usort($row, fn ($a, $b) => $b['amount'] <=> $a['amount']);
                foreach ($row as $rank => $b) {
                    $planned[] = $b + [
                        'status' => ! $resolved ? 'pending' : ($rank < 5 ? 'won' : 'lost'),
                        'rank'   => $resolved && $rank < 5 ? $rank + 1 : null,
                    ];
                }
            }
        }

        // One bid ad + one payment per advertiser, covering all of their bids.
        $ads = $payments = [];
        foreach (collect($planned)->groupBy('user') as $userId => $bids) {
            $total  = (int) $bids->sum('amount');
            $format = 'image';              // bid slots are images only (no video, no banners)
            [$w, $h] = [640, 1080];
            $adId = (string) Str::uuid();
            DB::table('advertisements')->insert([
                'id' => $adId, 'user_id' => $userId, 'campaign_type' => 'bid', 'broadcaster_id' => null,
                'slug' => 'bid-' . Str::lower(Str::random(8)), 'title' => 'Match slot bid ' . strtoupper(Str::random(4)),
                'file_type' => 'image', 'ad_format' => $format, 'width' => $w, 'height' => $h,
                'file_path' => 'ads/bid-' . Str::lower(Str::random(6)) . '.png', 'duration' => 10, 'price' => $total,
                'status' => 'active', 'content_category' => $bids[0]['category'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ads[$userId]      = $adId;
            $payments[$userId] = $this->makePayment($userId, $total, 'advertisement');
        }

        $feePercent = (float) config('ads.bid_fee_percent', 5);
        $refundedByPayment = [];

        $rows = collect($planned)->map(function ($b) use ($ads, $payments, $feePercent, &$refundedByPayment) {
            // A lost bid was refunded at 95%; the 5% bid cost is kept.
            $lost = $b['status'] === 'lost';
            $fee = $lost ? (int) ceil($b['amount'] * $feePercent / 100) : 0;
            $refund = $lost ? $b['amount'] - $fee : 0;
            if ($lost) {
                $refundedByPayment[$payments[$b['user']]] = ($refundedByPayment[$payments[$b['user']]] ?? 0) + $refund;
            }

            return [
                'id' => (string) Str::uuid(), 'match_id' => $b['match'], 'advertisement_id' => $ads[$b['user']],
                'user_id' => $b['user'], 'payment_id' => $payments[$b['user']], 'period' => $b['period'],
                'slot_rank' => $b['rank'], 'status' => $b['status'], 'amount' => $b['amount'], 'currency' => 'KES',
                'fee_amount' => $fee, 'refund_amount' => $refund, 'refunded_at' => $lost ? now() : null,
                'created_at' => now()->subDays(random_int(0, 10)), 'updated_at' => now(),
            ];
        })->all();

        foreach ($refundedByPayment as $paymentId => $amount) {
            DB::table('payments')->where('id', $paymentId)->update(['refunded_amount' => $amount, 'refunded_at' => now()]);
            DB::table('transactions')->insert([
                'id' => (string) Str::uuid(), 'payment_id' => $paymentId, 'status' => 'refund', 'provider' => 'mpesa',
                'metadata' => json_encode(['amount' => $amount, 'reason' => 'Bids did not win a slot', 'fee_percent_kept' => $feePercent]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // A couple of bids whose M-Pesa payment failed, so "failed" shows up next to won and lost.
        $upcoming = DB::table('matches')->where('status', 'scheduled')->limit(3)->pluck('id');
        if ($upcoming->isNotEmpty()) {
            $userId = array_key_first($ads);
            $failedPayment = $this->makePayment($userId, 6000 * $upcoming->count(), 'advertisement', 'failed');
            foreach ($upcoming as $matchId) {
                $rows[] = [
                    'id' => (string) Str::uuid(), 'match_id' => $matchId, 'advertisement_id' => $ads[$userId], 'user_id' => $userId,
                    'payment_id' => $failedPayment, 'period' => 'fulltime', 'slot_rank' => null, 'status' => 'payment_failed',
                    'amount' => 6000, 'currency' => 'KES', 'fee_amount' => 0, 'refund_amount' => 0, 'refunded_at' => null,
                    'created_at' => now()->subDays(2), 'updated_at' => now(),
                ];
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('match_bids')->insert($chunk);
        }
    }
}
