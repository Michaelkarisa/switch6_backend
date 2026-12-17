<?php

namespace App\Services;

use App\Models\Advertisement;
use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\MatchModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Is my money doing the work?" for a campaign: how many people it reached, what it cost, and the cost per viewer.
 *
 * Ads are part of the video stream, so each ad is simply played or not (see AdPlayService). Every play is a stream
 * event that records the concurrent viewers on each platform at that moment.
 *
 * REACH: for each match and platform, the largest audience that was watching while the ad played. Reach is the sum
 * over matches and platforms. It is NOT de-duplicated: platforms do not say who watched, so a person who watched two
 * matches counts twice. When one ad plays several times in a match the audiences overlap, so only the largest is
 * counted, which makes reach a safe lower bound.
 *
 * SPEND: what the advertiser paid and did not get back. Won bids count in full, lost bids count the fee that was
 * kept, bids still waiting for a result are shown as `pending` and left out of the cost per viewer.
 */
class CampaignValueService
{
    public const CURRENCY = 'KES';

    public function __construct(private BidRefundService $refunds, private AdPlayService $adPlays)
    {
    }

    public function forAd(string $adId): array
    {
        $ad    = Advertisement::with('payment')->find($adId);
        $plays = $this->adPlays->plays([$adId]);

        $reach = $this->summariseReach($this->cells($plays), $plays->pluck('match_id')->filter()->unique()->values(), $plays);
        $spend = $ad ? $this->spend($ad) : $this->emptySpend();

        return ['reach' => $reach, 'spend' => $spend, 'efficiency' => $this->efficiency($spend['total'], $reach['total'], $plays->count())];
    }

    /**
     * The advertiser's whole account: reach, spend and cost per viewer, plus the same for each campaign.
     * A match that two of the advertiser's ads ran in counts once in the account reach.
     */
    public function forAdvertiser(string $userId): array
    {
        $ads    = Advertisement::with('payment')->where('user_id', $userId)->get();
        $adIds  = $ads->pluck('id');
        $plays  = $this->adPlays->plays($adIds);
        $byAd   = $plays->groupBy('ad_id');
        $matchIds = $plays->pluck('match_id')->filter()->unique()->values();

        $matchBids  = $adIds->isEmpty() ? collect() : MatchBid::whereIn('advertisement_id', $adIds)->get()->groupBy('advertisement_id');
        $leagueBids = $adIds->isEmpty() ? collect() : LeagueBid::whereIn('advertisement_id', $adIds)->get()->groupBy('advertisement_id');

        $perAd = [];
        $acct  = $this->emptySpend();
        foreach ($ads as $ad) {
            $adPlays = $byAd[$ad->id] ?? collect();
            $cells   = $this->cells($adPlays);
            $reach   = array_sum(array_map(fn ($platforms) => array_sum(array_column($platforms, 'viewers')), $cells));
            $spend   = $this->spend($ad, $matchBids[$ad->id] ?? collect(), $leagueBids[$ad->id] ?? collect());

            foreach (['total', 'general', 'match_bids', 'league_bids', 'pending'] as $k) {
                $acct[$k] += $spend[$k];
            }
            $perAd[$ad->id] = [
                'plays'           => $adPlays->count(),
                'matches'         => $adPlays->pluck('match_id')->filter()->unique()->count(),
                'reach'           => (int) $reach,
                'spend'           => $spend['total'],
                'cost_per_viewer' => $reach > 0 && $spend['total'] > 0 ? round($spend['total'] / $reach, 2) : null,
            ];
        }

        // Account reach: a match where several of the advertiser's ads played counts once (largest audience per platform).
        $reach = $this->summariseReach($this->cells($plays), $matchIds, $plays);
        $eff   = $this->efficiency($acct['total'], $reach['total'], $plays->count());

        return [
            'reach'      => ['matches' => $reach['matches'], 'total' => $reach['total'], 'basis' => $reach['basis'],
                             'by_platform' => $reach['by_platform'], 'plays_without_audience' => $reach['plays_without_audience']],
            'spend'      => $acct,
            'efficiency' => ['cost_per_viewer' => $eff['cost_per_viewer'], 'cost_per_1000_viewers' => $eff['cost_per_1000_viewers'], 'cost_per_play' => $eff['cost_per_play']],
            'per_ad'     => (object) $perAd,
        ];
    }

    /* ── Reach ──────────────────────────────────────────────────── */

    /** match => platform => [viewers, basis] (see AdPlayService::cells). */
    private function cells(Collection $plays): array
    {
        return $this->adPlays->cells($plays);
    }

    private function summariseReach(array $cells, Collection $matchIds, Collection $plays): array
    {
        $withoutAudience = $plays->filter(fn ($p) => $p->audience === [])->count();
        if ($matchIds->isEmpty()) {
            return ['matches' => 0, 'total' => 0, 'basis' => 'none', 'by_platform' => (object) [], 'by_match' => [], 'plays_without_audience' => $withoutAudience];
        }

        $matches = MatchModel::with(['homeClub:id,name', 'awayClub:id,name'])->whereIn('id', $matchIds)->get()->keyBy('id');

        $byMatch = $byPlatform = [];
        foreach ($cells as $matchId => $platforms) {
            $m = $matches[$matchId] ?? null;
            $byMatch[] = [
                'match_id'   => $matchId,
                'label'      => $m ? trim(($m->homeClub?->name ?? '') . ' vs ' . ($m->awayClub?->name ?? '')) : 'Match',
                'match_date' => $m?->match_date?->toDateString(),
                'viewers'    => array_sum(array_column($platforms, 'viewers')),
                'platforms'  => (object) $platforms,
            ];
            foreach ($platforms as $name => $c) {
                $p = $byPlatform[$name] ?? ['viewers' => 0, 'matches' => 0];
                $p['viewers'] += $c['viewers'];
                $p['matches']++;
                $byPlatform[$name] = $p;
            }
        }
        usort($byMatch, fn ($a, $b) => $b['viewers'] <=> $a['viewers']);

        return [
            'matches'                => $matchIds->count(),
            'total'                  => array_sum(array_column($byMatch, 'viewers')),
            'basis'                  => $byMatch ? 'concurrent_at_play' : 'none',
            'by_platform'            => (object) array_map(fn ($p) => $p + ['basis' => 'concurrent_at_play'], $byPlatform),
            'by_match'               => $byMatch,
            'plays_without_audience' => $withoutAudience,
        ];
    }

    /* ── Spend ──────────────────────────────────────────────────── */

    private function spend(Advertisement $ad, ?Collection $matchBids = null, ?Collection $leagueBids = null): array
    {
        $general = 0;
        if (in_array($ad->campaign_type, ['general', 'self'], true) && $ad->payment?->status === 'completed') {
            $general = (int) $ad->price;
        }

        [$matchSpend, $matchPending]   = $this->bidSpend($matchBids ?? MatchBid::where('advertisement_id', $ad->id)->get());
        [$leagueSpend, $leaguePending] = $this->bidSpend($leagueBids ?? LeagueBid::where('advertisement_id', $ad->id)->get());

        return [
            'currency'    => self::CURRENCY,
            'total'       => $general + $matchSpend + $leagueSpend,
            'general'     => $general,
            'match_bids'  => $matchSpend,
            'league_bids' => $leagueSpend,
            'pending'     => $matchPending + $leaguePending, // paid but not decided yet; not counted in the total
        ];
    }

    /** @return array{0:int,1:int} [net spent, still pending] */
    private function bidSpend(Collection $bids): array
    {
        $spent = $pending = 0;
        foreach ($bids as $b) {
            $amount = (int) $b->amount;
            switch ($b->status) {
                case 'won':
                    $spent += $amount;
                    break;
                case 'lost':
                    // Only the fee is kept; the rest comes back (or already did).
                    $spent += (int) $b->fee_amount > 0 ? (int) $b->fee_amount : $this->refunds->split($amount)['fee'];
                    break;
                case 'payment_failed':
                case 'pending_payment':
                    break; // nothing was paid
                default:
                    $pending += $amount;
            }
        }

        return [$spent, $pending];
    }

    private function emptySpend(): array
    {
        return ['currency' => self::CURRENCY, 'total' => 0, 'general' => 0, 'match_bids' => 0, 'league_bids' => 0, 'pending' => 0];
    }

    /* ── Efficiency ─────────────────────────────────────────────── */

    private function efficiency(int $spent, int $reach, int $plays): array
    {
        $per = fn (int $n) => $n > 0 && $spent > 0 ? round($spent / $n, 2) : null;

        return [
            'cost_per_viewer'       => $per($reach),
            'cost_per_1000_viewers' => $reach > 0 && $spent > 0 ? round($spent / $reach * 1000, 2) : null,
            'cost_per_play'         => $per($plays),
        ];
    }
}
