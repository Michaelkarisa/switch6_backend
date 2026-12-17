<?php

namespace App\Services;

use App\Models\Advertisement;
use App\Models\League;
use App\Models\LeagueBid;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * League sponsorship auction. Unlike a per-match bid, a winning league bid plays in EVERY match of
 * that league, in the chosen period (before_match | first_half | halftime | second_half | fulltime).
 *
 *  • Vetted advertisers only: a finance admin must approve the advertiser as a league sponsor first.
 *  • One auction per (league, period); the first bid must be at least `ads.league_min_bid` (KES 50,000).
 *  • Each bid after that must beat the current highest paid bid.
 *  • Bidding stays open until the league starts (its start date); then the top
 *    `ads.league_slots_per_period` paid bids win slot ranks 1..N. A league with no start date set falls back to
 *    `ads.league_bidding_window_hours` after the first bid, so its auction can still be resolved.
 *  • At serve time AdTargetingService::getads() plays league sponsors first, then match bidders,
 *    then general campaigns.
 */
class LeagueBidService
{
    public function __construct(
        private AuditLogService $audit,
        private PaymentService $payment,
        private AdPricingService $pricing,
        private AdFormatService $formats,
        private BidRefundService $refunds,
        private NotificationService $notifications,
    ) {}

    /** Leagues that still have matches to come, busiest first. */
    public function eligibleLeagues(?string $search = null): Collection
    {
        return League::query()
            ->withCount(['matches as upcoming_matches_count' => fn ($q) => $q->whereIn('status', ['scheduled', 'live'])])
            ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%"))
            ->get()
            ->filter(fn ($l) => $l->upcoming_matches_count > 0)
            ->sortByDesc('upcoming_matches_count')
            ->values();
    }

    public function currentHighestBid(string $leagueId, string $period): int
    {
        return (int) (LeagueBid::forPeriod($leagueId, $period)->whereIn('status', ['pending', 'won'])->max('amount') ?? 0);
    }

    public function minimumNextBid(string $leagueId, string $period): int
    {
        return max($this->pricing->leagueBasePrice(), $this->currentHighestBid($leagueId, $period) + 1);
    }

    /** When bidding closes: the moment the league starts (the beginning of its start date). */
    public function biddingDeadline(string $leagueId, string $period): ?Carbon
    {
        $start = League::whereKey($leagueId)->value('start_date');
        if ($start) {
            return Carbon::parse($start)->startOfDay();
        }

        // No start date on the league: close a set time after the first bid instead of never.
        $first = LeagueBid::forPeriod($leagueId, $period)->min('created_at');

        return $first ? Carbon::parse($first)->addHours((int) config('ads.league_bidding_window_hours', 72)) : null;
    }

    public function auctionStatus(string $leagueId, string $period): array
    {
        $deadline = $this->biddingDeadline($leagueId, $period);
        $slots    = (int) config('ads.league_slots_per_period', 5);

        return [
            'base_price'       => $this->pricing->leagueBasePrice(),
            'current_highest'  => $this->currentHighestBid($leagueId, $period),
            'minimum_next_bid' => $this->minimumNextBid($leagueId, $period),
            'deadline'         => $deadline?->toIso8601String(),
            'bidding_closed'   => $deadline && now()->greaterThan($deadline),
            'slots_total'      => $slots,
            'bids_count'       => min($slots, LeagueBid::forPeriod($leagueId, $period)->whereIn('status', ['pending', 'won'])->count()),
        ];
    }

    /**
     * $data['bids'] = [['league_id' => ..., 'period' => ..., 'amount' => ...], ...]
     */
    public function createBidCampaign(User $user, array $data): array
    {
        if (! $user->hasRole('advertiser')) {
            throw ValidationException::withMessages(['bids' => ['Only advertisers can sponsor leagues.']]);
        }

        $profile = $user->advertiserProfile;
        if (! $profile || ! $profile->canAdvertise()) {
            throw ValidationException::withMessages(['vetting' => [$profile?->blockedReason() ?? 'Complete your advertiser profile first.']]);
        }
        if (! $profile->is_league_sponsor) {
            throw ValidationException::withMessages([
                'vetting' => ['League sponsorship is limited to vetted advertisers. Apply for league sponsor approval first.'],
            ]);
        }

        $creative = $this->formats->resolve(
            (string) ($data['ad_format'] ?? 'image'),
            ($data['file'] ?? null) instanceof \Illuminate\Http\UploadedFile ? $data['file'] : null,
            isset($data['width']) ? (int) $data['width'] : null,
            isset($data['height']) ? (int) $data['height'] : null,
        );
        $this->pricing->assertBidFileTypeAllowed($creative['file_type']);

        $total = 0;
        $seen  = [];
        foreach ($data['bids'] as $bid) {
            $key = $bid['league_id'] . '|' . $bid['period'];
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['bids' => ['Each league and period can only be bid on once per campaign.']]);
            }
            $seen[$key] = true;

            $deadline = $this->biddingDeadline($bid['league_id'], $bid['period']);
            if ($deadline && now()->greaterThan($deadline)) {
                throw ValidationException::withMessages(['bids' => ["Bidding has closed for this league ({$bid['period']})."]]);
            }

            $min = $this->minimumNextBid($bid['league_id'], $bid['period']);
            if ((int) $bid['amount'] < $min) {
                throw ValidationException::withMessages([
                    'bids' => ["Bid for {$bid['period']} must be at least KES " . number_format($min) . '.'],
                ]);
            }
            $total += (int) $bid['amount'];
        }

        // Processing fee on top of the bids, shown to the advertiser before they pay. Refunds return the full bid amount.
        $refunds = app(BidRefundService::class);
        $fee     = array_sum(array_map(fn ($b) => $refunds->feeFor((int) $b['amount']), $data['bids']));

        return DB::transaction(function () use ($user, $data, $total, $fee, $refunds, $creative, $profile) {
            $ad = Advertisement::create($creative + [
                'user_id'          => $user->id,
                'title'            => $data['title'],
                'file_path'        => ($data['file'] ?? null) instanceof \Illuminate\Http\UploadedFile
                                        ? $data['file']->store('ads', 'public')
                                        : ($data['file_path'] ?? ''),
                'duration'         => (int) config('ads.default_image_seconds', 10),
                'status'           => 'pending',
                'campaign_type'    => 'league',
                'target_tags'      => isset($data['target_tags']) ? (array) $data['target_tags'] : null,
                'price'            => $total,
                'content_category' => $profile->category,
                'banner_type'      => $creative['ad_format'] === 'banner' ? ($data['banner_type'] ?? 'custom') : null,
                'banner_details'   => $creative['ad_format'] === 'banner' ? ($data['banner_details'] ?? null) : null,
            ]);

            $paymentId = $this->payment->pay($user, [
                'amount'   => $total + $fee,   // bids + processing fee
                'currency' => $data['currency'] ?? 'KES',
                'details'  => $data['details'] ?? [],
                'method'   => $data['method'] ?? 'mpesa',
                'type'     => 'advertisement',
            ]);

            if (! $paymentId) {
                throw ValidationException::withMessages(['payment' => ['Could not initiate payment. Please try again.']]);
            }

            $ad->update(['payment_id' => $paymentId]);

            foreach ($data['bids'] as $bid) {
                LeagueBid::create([
                    'league_id'        => $bid['league_id'],
                    'advertisement_id' => $ad->id,
                    'user_id'          => $user->id,
                    'payment_id'       => $paymentId,
                    'period'           => $bid['period'],
                    'amount'           => $bid['amount'],
                    'fee_amount'       => $refunds->feeFor((int) $bid['amount']),   // processing fee, not refundable
                    'currency'         => $data['currency'] ?? 'KES',
                    'status'           => 'pending_payment',
                ]);
            }

            $this->audit->log('league_bid_campaign_created', 'league_bids', 'League bid campaign created',
                ['ad_id' => $ad->id, 'total' => $total, 'bids' => count($data['bids'])], $ad, userId: $user->id);

            return ['advertisement' => $ad->fresh(), 'payment_id' => $paymentId, 'total' => $total, 'processing_fee' => $fee, 'payable' => $total + $fee];
        });
    }

    public function myBids(User $user): Collection
    {
        return LeagueBid::with(['league:id,name,logo_url', 'ad'])->where('user_id', $user->id)->latest()->get();
    }

    public function expiredAuctions(): Collection
    {
        return LeagueBid::where('status', 'pending')
            ->select('league_id', 'period')->distinct()->get()
            ->filter(function ($row) {
                $deadline = $this->biddingDeadline($row->league_id, $row->period);

                return $deadline && now()->greaterThan($deadline);
            })->values();
    }

    public function resolveSlots(string $leagueId, string $period): array
    {
        $slots = (int) config('ads.league_slots_per_period', 5);

        return DB::transaction(function () use ($leagueId, $period, $slots) {
            $bids = LeagueBid::forPeriod($leagueId, $period)
                ->where('status', 'pending')
                ->orderByDesc('amount')->orderBy('created_at')->get();

            $winners = $bids->take($slots)->values();
            $losers  = $bids->slice($slots);

            $winners->each(fn (LeagueBid $b, int $i) => $b->update(['status' => 'won', 'slot_rank' => $i + 1]));
            $losers->each(function (LeagueBid $b) {
                $b->update(['status' => 'lost']);
                $this->refunds->refundBid($b, 'League bid did not win a slot');   // 95% back, 5% bid cost kept
            });

            $winners->each(function (LeagueBid $b) {
                if ($b->user_id && ($user = \App\Models\User::find($b->user_id))) {
                    $this->notifications->notifyUser($user, ['type' => 'league_bid.won', 'kind' => 'success', 'title' => 'League sponsorship won',
                        'message' => 'Your ad will play in every match of the league this season.']);
                }
            });

            if ($winners->isNotEmpty()) {
                $this->audit->log('league_slots_resolved', 'league_bids', "League bid slots resolved ({$leagueId}, {$period})",
                    ['won' => $winners->count(), 'lost' => $losers->count()]);
            }

            return ['won' => $winners->count(), 'lost' => $losers->count()];
        });
    }
}
