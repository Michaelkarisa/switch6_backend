<?php

namespace App\Services;

use App\Models\MatchAdRevenue;
use App\Models\MatchBid;
use App\Models\MatchModel;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Computes and exposes broadcaster ad-revenue splits per match/period,
 * backing the broadcaster "Revenue" tab (how a match performs and how
 * much they expect to get paid). Currently only attributes revenue from
 * won, paid bid-tab slots — general-campaign revenue isn't tied to a
 * single match unambiguously, so it isn't split here yet.
 */
class MatchRevenueService
{
    public function __construct(private FeatureRestrictionService $restrictions) {}

    /**
     * Recompute (upsert) the revenue split for every period of a match
     * that has resolved (won) bid slots. Call after resolveSlots().
     */
    public function recomputeForMatch(MatchModel $match): Collection
    {
        if (! config('ads.revenue_sharing_enabled', true)) {
            return collect();
        }

        $sharePercent = (float) config('ads.broadcaster_revenue_share_percent', 50);
        $results = collect();

        // Disbursed money is final: never rewrite those figures.
        if (MatchAdRevenue::where('match_id', $match->id)->whereIn('payout_status', ['disbursed', 'paid'])->exists()) {
            return $results;
        }

        // Match revenue is strictly match bids + general campaigns. League bids belong to the league.
        $grossBy = [];
        foreach (AdPricingService::PERIODS as $period) {
            $grossBy[$period] = (int) MatchBid::forPeriod($match->id, $period)->won()->sum('amount');
        }
        $grossBy['general'] = $this->generalGross($match->id);

        foreach (array_filter($grossBy) as $period => $gross) {
            $share = (int) round($gross * $sharePercent / 100);
            $platformAmount = $gross - $share;

            // A flagged or switched-off match earns nothing; the share is shown as withheld with the reason.
            $flagged = $match->flagged_at !== null;
            $restriction = $flagged ? null : $this->restrictions->restrictionFor('match_revenue', $match);
            $isWithheld = $flagged || $restriction !== null;

            $results->push(MatchAdRevenue::updateOrCreate(
                ['match_id' => $match->id, 'period' => $period],
                [
                    'broadcaster_id'     => $match->author_id,
                    'gross_amount'       => $gross,
                    'broadcaster_amount' => $isWithheld ? 0 : $share,
                    'platform_amount'    => $platformAmount,
                    'withheld_amount'    => $isWithheld ? $share : 0,
                    'withheld_reason'    => $flagged ? 'Flagged for misconduct' : $restriction?->reason,
                    'share_percent'      => $sharePercent,
                ]
            ));
        }

        return $results;
    }

    /**
     * General campaigns, once finished: cost per view = price / all views recorded during the ad's plays;
     * this match earns cost per view x the views during its own plays (from stream events).
     */
    private function generalGross(string $matchId): int
    {
        $adPlays = app(AdPlayService::class);
        $ids = $adPlays->plays(null, [$matchId])->pluck('ad_id')->unique();
        $views = fn ($plays) => $plays->sum(fn ($p) => array_sum($p->audience));
        $gross = 0.0;

        foreach (\App\Models\Advertisement::with('payment')->whereIn('id', $ids)->where('campaign_type', 'general')->get() as $ad) {
            if (in_array($ad->status, ['active', 'paused'], true) || $ad->payment?->status !== 'completed') {
                continue;
            }
            $all = $adPlays->plays([$ad->id]);
            if (($total = $views($all)) > 0) {
                $gross += $ad->price / $total * $views($all->where('match_id', $matchId));
            }
        }

        return (int) round($gross);
    }

    /** Revenue tab: every match a broadcaster has earned (or could earn) from. */
    public function forBroadcaster(User $user): Collection
    {
        return MatchAdRevenue::with(['match.homeClub', 'match.awayClub'])
            ->where('broadcaster_id', $user->id)
            ->latest()
            ->get();
    }

    public function summaryForBroadcaster(User $user): array
    {
        $rows = $this->forBroadcaster($user);

        return [
            'enabled'      => config('ads.revenue_sharing_enabled', true),
            'total_gross'  => $rows->sum('gross_amount'),
            'total_earned' => $rows->sum('broadcaster_amount'),
            'total_withheld' => $rows->sum('withheld_amount'),
            'leagues'      => \App\Models\LeagueAdRevenue::with('league')->where('owner_id', $user->id)->get(),
            'matches'      => $rows,
        ];
    }

    public function forMatch(MatchModel $match): Collection
    {
        return MatchAdRevenue::where('match_id', $match->id)->get();
    }
}
