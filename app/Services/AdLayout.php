<?php

namespace App\Services;

use App\Models\Advertisement;

/**
 * How the player must lay an ad out on screen, so the app and the media server don't each guess.
 *
 *   video          fullscreen: used before the match, at half time and at full time (play is paused)
 *   image/banner   split_right: play never stops, so the live video shrinks to 2/3 of the screen width
 *                  and the ad takes the right-hand 1/3 (the image format is exactly that 1/3 column)
 */
final class AdLayout
{
    public const VIDEO_WIDTH_PCT = 66.67;
    public const AD_WIDTH_PCT    = 33.33;

    /** @return array{mode:string,video_width_pct:float,ad_width_pct:float,ad_position:?string} */
    public static function for(Advertisement $ad, ?string $period = null): array
    {
        if ($ad->file_type === 'video') {
            return ['mode' => 'fullscreen', 'video_width_pct' => 100.0, 'ad_width_pct' => 100.0, 'ad_position' => null];
        }

        return [
            'mode'            => 'split_right',
            'video_width_pct' => self::VIDEO_WIDTH_PCT,
            'ad_width_pct'    => self::AD_WIDTH_PCT,
            'ad_position'     => 'right',
        ];
    }
}
