<?php

namespace App\Services;

use App\Models\Advertisement;

/**
 * Handles the mechanics of pushing an ad into a live stream and logging
 * that it happened (via a stream event). Ad *selection* logic lives in AdTargetingService (this
 * used to duplicate that logic — now delegates to it) so there's a single
 * place that decides which ad wins a slot.
 */
class AdvertisementInjectionService
{
    public function __construct(private AdTargetingService $targeting) {}

    /** Same as inject() but starting from the advertisement's id. */
    public function injectById(string $adId, $match, $streamId)
    {
        return $this->inject(\App\Models\Advertisement::findOrFail($adId), $match, $streamId);
    }

    public function inject($ad, $match, $streamId)
    {
        // Nothing is logged here: the broadcast app logs the play as a stream event (type 'ad') when it airs,
        // and that event carries the audience at the time. See AdPlayService.

        return [
            'file_type' => $ad->file_type,
            'file_path' => $ad->file_path,
            'duration'  => $ad->duration,
            'layout'    => AdLayout::for($ad),   // fullscreen for video, 2/3 match + 1/3 ad for images
        ];
    }

    /**
     * Pick the best active advertisement for a given match and period.
     * Used by AdvertisementStreamController::forMatch.
     */
    public function selectForMatch(?string $matchId, ?string $period): ?Advertisement
    {
        return $this->targeting->pickBestAd($matchId, $period);
    }
}
