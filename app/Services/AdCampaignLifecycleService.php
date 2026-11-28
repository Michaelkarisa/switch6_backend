<?php

namespace App\Services;

use App\Models\AdEvent;
use App\Models\Advertisement;
use App\Models\LeagueBid;
use App\Models\MatchModel;
use Illuminate\Support\Facades\DB;

/**
 * Two kinds of campaign end in two different ways.
 *
 *  GENERAL   runs in any league and ends once it has appeared in the number of matches the advertiser
 *            bought (match_count) and those matches are over.
 *  LEAGUE    belongs to one league and runs through the WHOLE season: every match of that league, including
 *            ones added later, until the league has no scheduled or live matches left.
 */
class AdCampaignLifecycleService
{
    /** A league season is over when it has matches and none of them is still scheduled or live. */
    public function leagueSeasonFinished(string $leagueId): bool
    {
        $total = MatchModel::where('league_id', $leagueId)->count();
        if ($total === 0) {
            return false;
        }

        return ! MatchModel::where('league_id', $leagueId)->whereIn('status', ['scheduled', 'live'])->exists();
    }

    /** @return array{general_expired:int, league_bids_completed:int, league_ads_expired:int} */
    public function closeFinished(): array
    {
        return DB::transaction(function () {
            return [
                'general_expired'       => $this->expireGeneral(),
                ...$this->completeLeagueSeasons(),
            ];
        });
    }

    private function expireGeneral(): int
    {
        $expired = 0;

        Advertisement::where('campaign_type', 'general')->where('status', 'active')->whereNotNull('match_count')->get()
            ->each(function (Advertisement $ad) use (&$expired) {
                $served = AdEvent::where('advertisement_id', $ad->id)->where('event_type', 'injected')
                    ->whereNotNull('match_id')->distinct()->pluck('match_id');

                if ($served->count() < $ad->match_count) {
                    return;
                }
                $stillRunning = MatchModel::whereIn('id', $served)->whereIn('status', ['scheduled', 'live'])->exists();
                if (! $stillRunning) {
                    $ad->update(['status' => 'expired']);
                    $expired++;
                }
            });

        return $expired;
    }

    /** @return array{league_bids_completed:int, league_ads_expired:int} */
    private function completeLeagueSeasons(): array
    {
        $bidsDone = 0;
        $adsDone  = 0;

        $leagueIds = LeagueBid::where('status', 'won')->pluck('league_id')->unique();
        foreach ($leagueIds as $leagueId) {
            if ($this->leagueSeasonFinished($leagueId)) {
                $bidsDone += LeagueBid::where('league_id', $leagueId)->where('status', 'won')->update(['status' => 'completed']);
            }
        }

        // A league campaign ends once none of its bids is still running.
        Advertisement::where('campaign_type', 'league')->where('status', 'active')->get()->each(function (Advertisement $ad) use (&$adsDone) {
            $running = LeagueBid::where('advertisement_id', $ad->id)->whereIn('status', ['won', 'pending', 'pending_payment'])->exists();
            $hasCompleted = LeagueBid::where('advertisement_id', $ad->id)->where('status', 'completed')->exists();
            if (! $running && $hasCompleted) {
                $ad->update(['status' => 'expired']);
                $adsDone++;
            }
        });

        return ['league_bids_completed' => $bidsDone, 'league_ads_expired' => $adsDone];
    }
}
