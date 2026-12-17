<?php

namespace App\Services;

use App\Models\StreamEvent;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Every ad play, read from stream events (type = 'ad'). This is the ONLY source of ad analytics.
 *
 * Ads are mixed into the video stream itself, so an ad was either played or it was not: there is no skip, no
 * "impression versus play" and no completion rate. Each stream event of type "ad" is one play. Its payload names the
 * ad (`advertisement_id`) and the slot (`period`), and the event carries the per-platform audience at that moment
 * (stream_events.viewers), which is what reach is measured from.
 */
class AdPlayService
{
    /**
     * @param  iterable<string>|null  $adIds     only these ads (null = any ad; an empty list = nothing)
     * @param  iterable<string>|null  $matchIds  only plays in these matches
     * @return Collection<int, object{ad_id:string, match_id:?string, period:?string, match_time:?int, occurred_at:Carbon, audience:array<string,int>}>
     *         audience = platform => concurrent viewers when the ad played (empty when none was recorded)
     */
    public function plays(?iterable $adIds = null, ?iterable $matchIds = null, ?Carbon $since = null, ?Carbon $until = null): Collection
    {
        $ads     = $adIds === null ? null : collect($adIds)->filter()->unique()->values();
        $matches = $matchIds === null ? null : collect($matchIds)->filter()->unique()->values();
        if (($ads && $ads->isEmpty()) || ($matches && $matches->isEmpty())) {
            return collect();
        }

        return StreamEvent::where('type', 'ad')
            ->whereNotNull('payload->advertisement_id')
            ->when($ads, fn ($q) => $q->whereIn('payload->advertisement_id', $ads->all()))
            ->when($matches, fn ($q) => $q->whereIn('match_id', $matches->all()))
            ->when($since, fn ($q) => $q->where('occurred_at', '>=', $since))
            ->when($until, fn ($q) => $q->where('occurred_at', '<=', $until))
            ->orderBy('occurred_at')
            ->get(['id', 'match_id', 'payload', 'match_period', 'match_time', 'viewers', 'occurred_at'])
            ->map(function (StreamEvent $e) {
                $audience = [];
                foreach (($e->viewers['platforms'] ?? []) as $platform => $p) {
                    if (($p['concurrent'] ?? null) !== null) {
                        $audience[strtolower($platform)] = (int) $p['concurrent'];
                    }
                }

                return (object) [
                    'ad_id'       => (string) ($e->payload['advertisement_id'] ?? ''),
                    'match_id'    => $e->match_id,
                    'period'      => $e->payload['period'] ?? $e->match_period,
                    'match_time'  => $e->match_time,
                    'occurred_at' => Carbon::parse($e->occurred_at),
                    'audience'    => $audience,
                ];
            })->values();
    }

    /** Matches an ad has played in. */
    public function matchesServed(string $adId): Collection
    {
        return StreamEvent::where('type', 'ad')->where('payload->advertisement_id', $adId)
            ->whereNotNull('match_id')->distinct()->pluck('match_id');
    }

    /** How many times each ad played in a match: ad_id => count. */
    public function playCountsForMatch(string $matchId): Collection
    {
        return $this->plays(null, [$matchId])->groupBy('ad_id')->map->count();
    }

    /** match => platform => [viewers, basis]: the largest audience on that platform while any of these plays ran. */
    public function cells(Collection $plays): array
    {
        $cells = [];
        foreach ($plays as $p) {
            if (! $p->match_id) {
                continue;
            }
            foreach ($p->audience as $platform => $viewers) {
                $current = $cells[$p->match_id][$platform]['viewers'] ?? 0;
                $cells[$p->match_id][$platform] = ['viewers' => max($current, $viewers), 'basis' => 'concurrent_at_play'];
            }
        }

        return $cells;
    }

    /** Reach of a set of plays: largest audience per match and platform, added up. Not de-duplicated. */
    public function reach(Collection $plays): int
    {
        return (int) array_sum(array_map(fn ($platforms) => array_sum(array_column($platforms, 'viewers')), $this->cells($plays)));
    }

    /** platform => [plays measured, average / largest audience while an ad played, reach]. Never added across platforms. */
    public function audienceByPlatform(Collection $plays): array
    {
        $values = [];
        foreach ($plays as $p) {
            foreach ($p->audience as $platform => $viewers) {
                $values[$platform][] = $viewers;
            }
        }
        $reach = [];
        foreach ($this->cells($plays) as $platforms) {
            foreach ($platforms as $platform => $c) {
                $reach[$platform] = ($reach[$platform] ?? 0) + $c['viewers'];
            }
        }

        $out = [];
        foreach ($values as $platform => $v) {
            $out[$platform] = [
                'plays'           => count($v),
                'avg_concurrent'  => (int) round(array_sum($v) / count($v)),
                'peak_concurrent' => (int) max($v),
                'reach'           => (int) ($reach[$platform] ?? 0),
            ];
        }

        return $out;
    }
}
