<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for ad pricing so it's never trusted from the
 * client. Images get a flat default duration; video is charged per second
 * beyond that default. Bid-tab prices additionally start from a
 * period-specific base the advertiser must meet or beat.
 */
class AdPricingService
{
    /** Every slot the stream injector knows about, in match order. */
    public const PERIODS = ['before_match', 'first_half', 'halftime', 'second_half', 'fulltime'];

    /** Video takes the whole screen, so it can only run in the natural breaks. */
    public const VIDEO_PERIODS = ['before_match', 'halftime', 'fulltime'];

    /** Periods that only images may use: they play during the half, every few minutes. */
    public const IN_MATCH_PERIODS = ['first_half', 'second_half'];

    /** Periods a given file type may be bought for. */
    public static function periodsFor(string $fileType): array
    {
        return $fileType === 'video' ? self::VIDEO_PERIODS : self::PERIODS;
    }

    /** How many times an in-match image appears in one half (every N minutes through 45). */
    public static function appearancesPerHalf(): int
    {
        return max(1, intdiv(45, max(1, (int) config('ads.image_interval_minutes', 10))));
    }

    /** Extra seconds cost for video beyond the free default duration. */
    public function extraSecondsCost(string $fileType, int $duration): int
    {
        if ($fileType !== 'video') {
            return 0;
        }

        $defaultSeconds = (int) config('ads.default_image_seconds', 10);
        $extraSeconds = max(0, $duration - $defaultSeconds);

        return $extraSeconds * (int) config('ads.price_per_second', 10);
    }

    /** Price for a general-tab campaign: flat base + any video overage. */
    public function generalCampaignPrice(string $fileType, int $duration): int
    {
        return (int) config('ads.general_campaign_base_price', 1000)
            + $this->extraSecondsCost($fileType, $duration);
    }

    /** Minimum starting bid for a given bid-tab period. */
    public function basePriceForPeriod(string $period): int
    {
        $base = config("ads.bid_base_prices.{$period}");

        if ($base === null) {
            throw ValidationException::withMessages([
                'period' => ['Period must be one of: ' . implode(', ', self::PERIODS) . '.'],
            ]);
        }

        return (int) $base;
    }

    /**
     * Bid-tab ads are image-only during live match periods, per spec.
     */
    public function assertBidFileTypeAllowed(string $fileType): void
    {
        if ($fileType !== 'image') {
            throw ValidationException::withMessages([
                'file_type' => ['Bid ad slots only accept images or banners (no video).'],
            ]);
        }
    }

    /** Minimum starting bid for a league sponsorship slot. */
    public function leagueBasePrice(): int
    {
        return (int) config('ads.league_min_bid', 50000);
    }

    /**
     * Validate + de-duplicate a list of slots, keeping canonical order. Video may only use the
     * three breaks; images may also use the first or second half.
     *
     * @param  array<int,string>  $periods
     * @return array<int,string>
     */
    public function normalisePeriods(array $periods, string $fileType = 'image'): array
    {
        $allowed = self::periodsFor($fileType);
        $clean   = array_values(array_unique(array_map('strval', $periods)));
        $invalid = array_diff($clean, $allowed);

        if ($clean === [] || $invalid !== []) {
            $msg = $fileType === 'video'
                ? 'Video ads take the whole screen, so they can only run before the match, at half-time or at full time.'
                : 'Choose one or more of: ' . implode(', ', $allowed) . '.';

            throw ValidationException::withMessages(['periods' => [$msg]]);
        }

        return array_values(array_intersect(self::PERIODS, $clean));
    }

    /** Price of one slot for a format. Video and image are priced separately. */
    public function slotPrice(string $fileType, string $period): int
    {
        $format = $fileType === 'video' ? 'video' : 'image';

        return (int) config("ads.general_slot_prices.{$format}.{$period}", 0);
    }

    /**
     * Price for a general campaign bought by slot: every chosen slot, in every match.
     *
     * @param  array<int,string>  $periods  already normalised
     */
    public function generalSlotsPrice(string $fileType, int $duration, array $periods, int $matchCount): int
    {
        $matchCount = max(1, min($matchCount, (int) config('ads.general_max_matches', 50)));
        $overage    = $this->extraSecondsCost($fileType, $duration);

        $perMatch = 0;
        foreach ($periods as $period) {
            $perMatch += $this->slotPrice($fileType, $period) + $overage;
        }

        return $perMatch * $matchCount;
    }

    /** Public pricing table so the UI can show the exact amount before submitting. */
    public function publicConfig(): array
    {
        return [
            'slots'              => self::PERIODS,
            'slots_by_format'    => ['video' => self::VIDEO_PERIODS, 'image' => self::PERIODS],
            'in_match_slots'     => self::IN_MATCH_PERIODS,
            'image_interval_minutes' => (int) config('ads.image_interval_minutes', 10),
            'appearances_per_half'   => self::appearancesPerHalf(),
            // Per format, per slot: video and image are priced differently.
            'slot_prices'        => [
                'video' => array_map('intval', config('ads.general_slot_prices.video', [])),
                'image' => array_map('intval', config('ads.general_slot_prices.image', [])),
            ],
            'default_seconds'    => (int) config('ads.default_image_seconds', 10),
            'price_per_second'   => (int) config('ads.price_per_second', 10),
            'max_matches'        => (int) config('ads.general_max_matches', 50),
            'bid_base_prices'    => array_map('intval', config('ads.bid_base_prices', [])),
            'slots_per_period'   => (int) config('ads.slots_per_period', 5),
            'league_min_bid'     => (int) config('ads.league_min_bid', 50000),
            'self_free_per_month' => (int) config('ads.self_free_per_month', 10),
            'self_extra_price'   => (int) config('ads.self_extra_price', 50),
            'currency'           => 'KES',
        ];
    }
}
