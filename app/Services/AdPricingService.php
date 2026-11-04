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
    /** The three slots the stream injector knows about (same ones bids use). */
    public const PERIODS = ['before_match', 'halftime', 'fulltime'];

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
                'period' => ['Period must be one of: before_match, halftime, fulltime.'],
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
                'file_type' => ['Bid-tab ad slots only accept images.'],
            ]);
        }
    }

    /**
     * Validate + de-duplicate a list of slots, keeping canonical order.
     *
     * @param  array<int,string>  $periods
     * @return array<int,string>
     */
    public function normalisePeriods(array $periods): array
    {
        $clean = array_values(array_unique(array_map('strval', $periods)));
        $invalid = array_diff($clean, self::PERIODS);

        if ($clean === [] || $invalid !== []) {
            throw ValidationException::withMessages([
                'periods' => ['Choose one or more of: before_match, halftime, fulltime.'],
            ]);
        }

        return array_values(array_intersect(self::PERIODS, $clean));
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
            $perMatch += (int) config("ads.general_slot_prices.{$period}", 0) + $overage;
        }

        return $perMatch * $matchCount;
    }

    /** Public pricing table so the UI can show the exact amount before submitting. */
    public function publicConfig(): array
    {
        return [
            'slots'              => self::PERIODS,
            'slot_prices'        => array_map('intval', config('ads.general_slot_prices', [])),
            'default_seconds'    => (int) config('ads.default_image_seconds', 10),
            'price_per_second'   => (int) config('ads.price_per_second', 10),
            'max_matches'        => (int) config('ads.general_max_matches', 50),
            'bid_base_prices'    => array_map('intval', config('ads.bid_base_prices', [])),
            'slots_per_period'   => (int) config('ads.slots_per_period', 5),
            'currency'           => 'KES',
        ];
    }
}
