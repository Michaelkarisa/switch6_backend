<?php

namespace App\Services;

use App\Models\MatchModel;

/**
 * Per-advertisement analytics, built from stream events (see AdPlayService).
 * Ads are part of the video stream, so an ad is played or it is not: there are no impressions, completion rates or
 * watch times. What matters is how often it played, in which match periods, and who was watching on each platform.
 */
class AdvertisementAnalyticsService
{
    public function __construct(private AdPlayService $adPlays, private CampaignValueService $value)
    {
    }

    public function summary(string $adId): array
    {
        $plays = $this->adPlays->plays([$adId]);

        $byPeriod = $plays->whereNotNull('period')->groupBy('period')->map->count()->sortDesc()->toArray();

        $perDay = $plays->groupBy(fn ($p) => $p->occurred_at->toDateString())
            ->map(fn ($g, $date) => ['date' => $date, 'count' => $g->count()])->sortKeys()->values()->all();

        $byMatch = $plays->whereNotNull('match_id')->groupBy('match_id')->map->count()->sortDesc()->take(10)->toArray();

        $matchLabels = MatchModel::with(['homeClub', 'awayClub'])->whereIn('id', array_keys($byMatch))->get()
            ->mapWithKeys(fn ($m) => [$m->id => ($m->homeClub?->name ?? 'Home') . ' vs ' . ($m->awayClub?->name ?? 'Away')]);

        // Audience on each platform while the ad was playing (per platform, never added together).
        $audience = [];
        foreach ($plays as $p) {
            foreach ($p->audience as $platform => $viewers) {
                $audience[$platform][] = $viewers;
            }
        }
        $audienceByPlatform = [];
        foreach ($audience as $platform => $values) {
            $audienceByPlatform[$platform] = [
                'plays'           => count($values),
                'avg_concurrent'  => (int) round(array_sum($values) / count($values)),
                'peak_concurrent' => (int) max($values),
            ];
        }

        $value = $this->value->forAd($adId);

        return [
            'plays'                  => $plays->count(),
            'matches'                => $plays->pluck('match_id')->filter()->unique()->count(),
            'by_period'              => $byPeriod,
            'plays_per_day'          => $perDay,
            'by_match'               => $byMatch,
            'match_labels'           => (object) $matchLabels->all(),
            'audience_by_platform'   => (object) $audienceByPlatform,
            'plays_without_audience' => $value['reach']['plays_without_audience'],
            'reach'                  => $value['reach'],
            'spend'                  => $value['spend'],
            'efficiency'             => $value['efficiency'],
        ];
    }
}
