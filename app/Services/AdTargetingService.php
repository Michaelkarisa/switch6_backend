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
     * Ads eligible to play for a given match+period, specific (bid-won)
     * slots first, then general campaigns filling any remaining slots.
     */
    public function getads(string $matchId, string $period): array
    {
        $matchAuthorId = MatchModel::where('id', $matchId)->value('author_id');

        $specific = \App\Models\MatchBid::with('ad')
            ->forPeriod($matchId, $period)
            ->won()
            ->orderBy('slot_rank')
            ->get()
            ->pluck('ad')
            ->filter(fn ($ad) => $ad && $ad->status === 'active')
            ->values();

        $generalNeeded = max(0, config('ads.slots_per_period', 5) - $specific->count());

        $general = collect();
        if ($generalNeeded > 0) {
            $general = Advertisement::where('status', 'active')
                ->where('campaign_type', 'general')
                ->where(function ($q) use ($period) {
                    $q->where('period', $period)->orWhereNull('period');
                })
                ->where(function ($q) use ($matchAuthorId) {
                    // Same self-advertise restriction as pickBestAd().
                    $q->whereNull('broadcaster_id')->orWhere('broadcaster_id', $matchAuthorId);
                })
                ->get()
                ->filter(fn ($ad) => $this->eligible($ad, $matchId, $period))
                ->shuffle()
                ->take($generalNeeded)
                ->values();
        }

        return $specific->merge($general)->values()->all();
    }

    /**
     * Slot / match-count rules for ads bought by slot. Ads without `periods` and
     * `match_count` (everything created before this feature) are always eligible,
     * exactly as before.
     */
    private function eligible(Advertisement $ad, ?string $matchId, ?string $period): bool
    {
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
