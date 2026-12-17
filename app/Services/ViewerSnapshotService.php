<?php

namespace App\Services;

use App\Models\MatchViews;

/**
 * What the audience looked like at one moment, per social platform the match streams to.
 * Reads the samples the pollers already store in match_views (so logging an event costs no API call).
 * A platform with no sample yet (for example YouTube before its poller exists) is listed with nulls.
 */
class ViewerSnapshotService
{
    private const SOCIAL = ['facebook', 'youtube'];

    public function __construct(private FeatureRestrictionService $restrictions)
    {
    }

    /** @return array|null per-platform audience at this moment; platforms are never added together */
    public function forMatch(string $matchId): ?array
    {
        $platforms = array_values(array_intersect($this->restrictions->platformsForMatch($matchId), self::SOCIAL));
        if (! $platforms) {
            return null;
        }

        $out = [];

        foreach ($platforms as $platform) {
            $concurrent = $this->latest($matchId, $platform, 'concurrent');
            $total      = $this->latest($matchId, $platform, 'total');
            $sampledAt  = collect([$concurrent?->created_at, $total?->created_at])->filter()->max();

            $out[$platform] = [
                'concurrent'  => $concurrent?->view_count,
                'total'       => $total?->view_count,
                'sampled_at'  => $sampledAt?->toIso8601String(),
                'age_seconds' => $sampledAt ? (int) $sampledAt->diffInSeconds(now()) : null,
            ];
        }

        return ['captured_at' => now()->toIso8601String(), 'platforms' => $out];
    }

    /** Oldest sample age in seconds across the platforms, or null when any platform has no sample. */
    public function oldestAge(?array $viewers): ?int
    {
        $ages = collect($viewers['platforms'] ?? [])->pluck('age_seconds');

        return ($ages->isEmpty() || $ages->contains(null)) ? null : (int) $ages->max();
    }

    private function latest(string $matchId, string $platform, string $metric): ?MatchViews
    {
        return MatchViews::where('match_id', $matchId)->where('platform', $platform)
            ->where('metric', $metric)->latest('created_at')->first();
    }
}
