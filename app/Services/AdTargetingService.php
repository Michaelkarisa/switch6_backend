<?php

namespace App\Services;

use App\Models\AdEvent;
use App\Models\Advertisement;
use App\Models\MatchModel;

class AdTargetingService
{
    public function pickBestAd(?string $matchId, ?string $period)
    {
        $matchAuthorId = $matchId ? MatchModel::where('id', $matchId)->value('author_id') : null;

        return Advertisement::where('status', 'active')
            ->where(function ($q) use ($period) {
                $q->where('period', $period)->orWhereNull('period');
            })
            ->where(function ($q) use ($matchAuthorId) {
                // Self-advertise ads (broadcaster_id set) can only play on
                // that broadcaster's own matches; everyone else's ads are
                // unrestricted.
                $q->whereNull('broadcaster_id')->orWhere('broadcaster_id', $matchAuthorId);
            })
            ->get()
            ->filter(fn ($ad) => $this->eligible($ad, $matchId, $period))
            ->sortByDesc(function ($ad) use ($matchId) {
                return $ad->events()
                    ->where('match_id', $matchId)
                    ->count();
            })
            ->first();
    }

    /**
     * Ads to play for a match + period, in priority order:
     *
     *   1. league sponsors  - won league bids; they play in every match of the league
     *   2. match bidders    - won per-match bids
     *   3. general ads      - advertiser campaigns bought by slot, plus the broadcaster's OWN self ads,
     *                         only used to fill whatever is left of the period's slots
     *
     * Bidders always beat general ads. A broadcaster's self ads never play on someone else's match.
     */
    public function getads(string $matchId, string $period): array
    {
        $match         = MatchModel::select('id', 'author_id', 'league_id')->find($matchId);
        $matchAuthorId = $match?->author_id;

        $leagueWinners = $match?->league_id
            ? \App\Models\LeagueBid::with('ad')
                ->forPeriod($match->league_id, $period)->won()->orderBy('slot_rank')->get()
                ->pluck('ad')->filter(fn ($ad) => $ad && $ad->status === 'active')->values()
            : collect();

        $matchWinners = \App\Models\MatchBid::with('ad')
            ->forPeriod($matchId, $period)
            ->won()
            ->orderBy('slot_rank')
            ->get()
            ->pluck('ad')
            ->filter(fn ($ad) => $ad && $ad->status === 'active')
            ->values();

        $bidders = $leagueWinners->merge($matchWinners)->unique('id')->values();

        $generalNeeded = max(0, (int) config('ads.slots_per_period', 5) - $bidders->count());

        $general = collect();
        if ($generalNeeded > 0) {
            $general = Advertisement::where('status', 'active')
                ->whereIn('campaign_type', ['general', 'self'])
                ->where(function ($q) use ($period) {
                    $q->where('period', $period)->orWhereNull('period');
                })
                ->where(function ($q) use ($matchAuthorId) {
                    // Self ads (broadcaster_id set) play only on that broadcaster's own matches.
                    $q->whereNull('broadcaster_id')->orWhere('broadcaster_id', $matchAuthorId);
                })
                ->get()
                ->filter(fn ($ad) => $this->eligible($ad, $matchId, $period))
                ->shuffle()
                ->take($generalNeeded)
                ->values();
        }

        return $bidders->merge($general)->values()
            ->each(fn ($ad) => $ad->setAttribute('layout', AdLayout::for($ad, $period)))   // how the player lays this ad out
            ->all();
    }

    /**
     * Slot / match-count rules for ads bought by slot. Ads without `periods` and
     * `match_count` (everything created before this feature) are always eligible,
     * exactly as before.
     */
    private function eligible(Advertisement $ad, ?string $matchId, ?string $period): bool
    {
        // Full-screen video never interrupts play: first_half / second_half are image-only.
        if ($ad->file_type === 'video' && in_array($period, AdPricingService::IN_MATCH_PERIODS, true)) {
            return false;
        }

        if (! empty($ad->periods) && $period !== null && ! in_array($period, $ad->periods, true)) {
            return false;
        }

        if ($ad->match_count && $matchId) {
            $served = AdEvent::where('advertisement_id', $ad->id)
                ->where('event_type', 'injected')
                ->whereNotNull('match_id')
                ->distinct()
                ->pluck('match_id');

            // Keep serving a match it already started on; otherwise only while matches remain.
            if (! $served->contains($matchId) && $served->count() >= $ad->match_count) {
                return false;
            }
        }

        return true;
    }
}
