<?php

namespace App\Services;

use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * "Bids on my ads": every bid an advertiser has placed, per-match and league, the ones that won AND the ones
 * that didn't go through, with what was refunded and the 5% bid cost that was kept.
 */
class AdvertiserBidsService
{
    /** Status groups the UI filters by. 'failed' = the payment didn't go through. */
    public const GROUPS = [
        'won'     => ['won', 'completed'],
        'lost'    => ['lost'],
        'pending' => ['pending', 'pending_payment'],
        'failed'  => ['payment_failed'],
    ];

    public function __construct(private BidRefundService $refunds) {}

    public function paginate(User $user, ?string $group, int $page = 1, int $perPage = 20): array
    {
        $all = $this->all($user);

        $counts = ['all' => $all->count()];
        foreach (self::GROUPS as $key => $statuses) {
            $counts[$key] = $all->whereIn('status', $statuses)->count();
        }

        $filtered = isset(self::GROUPS[$group]) ? $all->whereIn('status', self::GROUPS[$group])->values() : $all;

        return [
            'page' => new LengthAwarePaginator($filtered->forPage($page, $perPage)->values(), $filtered->count(), $perPage, $page),
            'counts' => $counts,
            'totals' => [
                'bid_value'    => (int) $all->whereNotIn('status', ['payment_failed', 'pending_payment'])->sum('amount'),
                'refunded'     => (int) $all->sum('refund_amount'),
                'bid_cost_kept' => (int) $all->whereNotIn('status', ['payment_failed', 'pending_payment'])->sum('fee_amount'),   // processing fees on paid bids
            ],
            'fee_percent' => $this->refunds->feePercent(),
        ];
    }

    /** @return Collection<int,array> */
    private function all(User $user): Collection
    {
        $match = MatchBid::with(['ad:id,title,ad_format,status', 'match.homeClub:id,name', 'match.awayClub:id,name', 'payment:id,status'])
            ->where('user_id', $user->id)->get()->map(fn (MatchBid $b) => $this->row($b, 'match',
                ($b->match?->homeClub?->name ?? '—') . ' vs ' . ($b->match?->awayClub?->name ?? '—'), $b->match?->match_date?->toDateString()));

        $league = LeagueBid::with(['ad:id,title,ad_format,status', 'league:id,name', 'payment:id,status'])
            ->where('user_id', $user->id)->get()->map(fn (LeagueBid $b) => $this->row($b, 'league', $b->league?->name ?? 'League', null));

        return $match->concat($league)->sortByDesc('created_at')->values();
    }

    private function row(MatchBid|LeagueBid $b, string $scope, string $target, ?string $date): array
    {
        // A lost bid that hasn't been refunded yet will come back at 95%; show what to expect.
        // New policy (fee stored when paid): the full bid comes back and the fee stays. Older bids keep the 95% rule.
        $expected = $b->status === 'lost' && ! $b->refunded_at
            ? ((int) $b->fee_amount > 0 ? ['fee' => (int) $b->fee_amount, 'refundable' => (int) $b->amount] : $this->refunds->split((int) $b->amount))
            : null;

        return [
            'id'            => $b->id,
            'scope'         => $scope,
            'target'        => $target,
            'match_date'    => $date,
            'period'        => $b->period,
            'amount'        => (int) $b->amount,
            'status'        => $b->status,
            'slot_rank'     => $b->slot_rank,
            'ad'            => $b->ad ? ['id' => $b->ad->id, 'title' => $b->ad->title, 'ad_format' => $b->ad->ad_format, 'status' => $b->ad->status] : null,
            'fee_amount'    => (int) $b->fee_amount,
            'refund_amount' => (int) $b->refund_amount,
            'refunded_at'   => $b->refunded_at,
            'expected_refund' => $expected['refundable'] ?? null,
            'expected_fee'    => $expected['fee'] ?? null,
            'payment_id'    => $b->payment_id,
            'created_at'    => $b->created_at,
        ];
    }
}
