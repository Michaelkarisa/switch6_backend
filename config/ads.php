<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ad pricing (general campaigns + bid campaigns)
    |--------------------------------------------------------------------------
    | Images get a flat default duration. Video is priced per second beyond
    | the default duration.
    */
    'default_image_seconds' => env('AD_DEFAULT_IMAGE_SECONDS', 10),
    'price_per_second' => env('AD_PRICE_PER_SECOND', 10), // KES, per second after the 10th
    'general_campaign_base_price' => env('AD_GENERAL_BASE_PRICE', 1000), // KES, first 10s of a general campaign

    /*
    |--------------------------------------------------------------------------
    | Periods (when an ad can play)
    |--------------------------------------------------------------------------
    | before_match  the moment the match session goes active
    | first_half    image ads only: repeats every `image_interval_minutes` during the 1st half
    | halftime
    | second_half   image ads only: repeats every `image_interval_minutes` during the 2nd half
    | fulltime
    | Video takes the whole screen, so it is limited to the three natural breaks.
    | Images take a third of the screen and can run during play.
    */
    'image_interval_minutes' => (int) env('AD_IMAGE_INTERVAL_MINUTES', 10),

    /*
    |--------------------------------------------------------------------------
    | General campaigns bought by slot
    |--------------------------------------------------------------------------
    | Price = (sum of the chosen slots' prices for THIS FORMAT + video overage per slot)
    |         x number of matches the ad will be shown in.
    | Video is full-screen exposure, so every slot costs about three times the image price.
    | An in-match image slot is shown every 10 minutes (about 4 times per half), so it is priced
    | by those appearances, not as a single showing.
    | Video overage (seconds beyond default_image_seconds x price_per_second) applies to every
    | slot play, because a longer ad uses more air time. Images have no overage.
    */
    'general_slot_prices' => [
        'video' => [
            'before_match' => env('AD_GENERAL_VIDEO_BEFORE_MATCH', 1500),
            'halftime'     => env('AD_GENERAL_VIDEO_HALFTIME', 2250),
            'fulltime'     => env('AD_GENERAL_VIDEO_FULLTIME', 1800),
        ],
        'image' => [
            'before_match' => env('AD_GENERAL_IMAGE_BEFORE_MATCH', 500),
            'first_half'   => env('AD_GENERAL_IMAGE_FIRST_HALF', 1000),
            'halftime'     => env('AD_GENERAL_IMAGE_HALFTIME', 750),
            'second_half'  => env('AD_GENERAL_IMAGE_SECOND_HALF', 1000),
            'fulltime'     => env('AD_GENERAL_IMAGE_FULLTIME', 600),
        ],
    ],
    'general_max_matches' => env('AD_GENERAL_MAX_MATCHES', 50),

    /*
    |--------------------------------------------------------------------------
    | Bid base prices (images only)
    |--------------------------------------------------------------------------
    | Advertisers must bid at or above the base for that period. 5 slots exist per period
    | per match; the 5 highest paid bids win. In-match periods start higher because the ad
    | repeats every 10 minutes through the half.
    */
    'bid_base_prices' => [
        'before_match' => env('AD_BID_BASE_BEFORE_MATCH', 5000),
        'first_half'   => env('AD_BID_BASE_FIRST_HALF', 8000),
        'halftime'     => env('AD_BID_BASE_HALFTIME', 7500),
        'second_half'  => env('AD_BID_BASE_SECOND_HALF', 8000),
        'fulltime'     => env('AD_BID_BASE_FULLTIME', 6000),
    ],

    'slots_per_period' => 5,

    /*
    |--------------------------------------------------------------------------
    | Ad formats (identical for advertisers and broadcasters)
    |--------------------------------------------------------------------------
    |  video   full screen, 16:9, anywhere from 720p (1280x720) to 1080p (1920x1080)
    |  image   one third of the screen width: 427 x 720 at 720p, 640 x 1080 at 1080p
    |  banner  4:3 card, wider than tall. Broadcasters' donation cards only (pay-bill / till / send money);
    |          advertisers cannot use banners.
    | `tolerance` is the allowed relative drift from the ideal aspect ratio.
    */
    'formats' => [
        'video'  => ['min_height' => 720, 'max_height' => 1088, 'min_width' => 1280, 'max_width' => 1920, 'ratio' => 16 / 9, 'tolerance' => 0.06, 'ideal' => '1280x720 up to 1920x1080', 'label' => 'Video'],
        'image'  => ['min_height' => 720, 'ratio' => 427 / 720, 'tolerance' => 0.06, 'ideal' => '427x720 (min), 640x1080 for 1080p', 'label' => 'Side image'],
        'banner' => ['min_height' => 300, 'ratio' => 4 / 3,    'tolerance' => 0.05, 'ideal' => '800x600', 'label' => 'Banner'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Broadcaster self-advertising (own matches only, Pro plan)
    |--------------------------------------------------------------------------
    | Free for the first N ads per calendar month, then a flat fee per ad.
    | Donation banners are a fundraising tool and are neither counted nor billed;
    | they are the only self ad a Standard plan can post.
    */
    'self_free_per_month' => (int) env('AD_SELF_FREE_PER_MONTH', 10),
    'self_extra_price'    => (int) env('AD_SELF_EXTRA_PRICE', 50),

    /*
    |--------------------------------------------------------------------------
    | League sponsorship bids (vetted advertisers only)
    |--------------------------------------------------------------------------
    | One auction per (league, period). Winners play in every match of the league.
    */
    /*
    |--------------------------------------------------------------------------
    | Bid refunds
    |--------------------------------------------------------------------------
    | Placing a bid has a cost: 5% of the bid is kept and is never refunded. Only 95% of any bid
    | amount can come back (e.g. a lost bid). An advertiser suspended for a policy violation gets nothing back.
    */
    'bid_fee_percent' => (float) env('AD_BID_FEE_PERCENT', 5),

    'league_min_bid'              => (int) env('AD_LEAGUE_MIN_BID', 50000),
    'league_slots_per_period'     => (int) env('AD_LEAGUE_SLOTS_PER_PERIOD', 5),
    'league_bidding_window_hours' => (int) env('AD_LEAGUE_BIDDING_WINDOW_HOURS', 72),

    /*
    |--------------------------------------------------------------------------
    | Re-sending the M-Pesa prompt
    |--------------------------------------------------------------------------
    | A prompt that is still in flight is left alone for this long (the STK
    | push stays live on the customer's phone for about a minute). After that
    | the customer may ask for a fresh one. Failed payments can be retried
    | straight away.
    */
    'payment_resend_after_seconds' => (int) env('AD_PAYMENT_RESEND_AFTER_SECONDS', 90),

    /*
    |--------------------------------------------------------------------------
    | Revenue share
    |--------------------------------------------------------------------------
    | Percentage of ad revenue for a match's bid slots that goes to the
    | broadcaster who owns that match, once the platform is actually
    | making money from advertising on it.
    */
    'broadcaster_revenue_share_percent' => (float) env('AD_BROADCASTER_REVENUE_SHARE_PERCENT', 50),

    // Whether broadcaster revenue-sharing is currently switched on. Per
    // spec this should only be enabled once the platform is actually
    // profitable from advertising overall — that's a finance-level call an
    // admin makes, not something computed automatically here.
    'league_platform_percent' => (float) env('AD_LEAGUE_PLATFORM_PERCENT', 10),
    'payout_days' => (int) env('AD_PAYOUT_DAYS', 3),

    'revenue_sharing_enabled' => (bool) env('AD_REVENUE_SHARING_ENABLED', true),

];
