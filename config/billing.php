<?php

/**
 * Pay-per-match pricing.
 *
 * A match pass is priced so that a club playing the AVERAGE number of matches per month pays about the same as the
 * monthly plan:  per-match price = monthly price ÷ matches per month  (rounded to the nearest KES 5). The video-quality
 * charge per match is worked out the same way. A club that streams more than the average is better off monthly.
 *
 * Grassroots clubs play three kinds of matches, so the average is built from all three:
 *
 *   1. LEAGUE  ≈ 3.0 a month. From the 2025/26 FKF structure (a Sept-June season of about nine months):
 *        Premier League (18 clubs) 34 matches · National Super League (20) 38 · Division One (4 zones of 16) 30 ·
 *        Women's Premier League (12) 22 · Women's NSL (24, zones of 12) 22 · Women's Division One (zones of 10) 18.
 *        Weighted by clubs: 4,804 matches ÷ 178 clubs ≈ 27 a season ≈ 3.0 a month.
 *
 *   2. TOURNAMENTS ≈ 1.0 a month. Community and Chapa Dimba-style tournaments are knockout or short pool events:
 *        a club averages about 2 matches per tournament (Chapa Dimba Lugari sub-county 2023: 24 teams, 30 matches, so
 *        1.25 per team in that round; clubs that go deeper play more). Assuming 6 tournaments a year: 12 ÷ 12 = 1.0.
 *
 *   3. FRIENDLIES ≈ 1.0 a month. ASSUMPTION: there is no published data for friendlies; one a month is used.
 *
 *   Total ≈ 5 matches a month.
 *
 * Items 2 and 3 are estimates. Replace them with real numbers once the platform has matches:
 *   php artisan billing:matches-per-month        (counts matches per club owner by type, suggests the figure and prices)
 * then set BILLING_MATCHES_PER_MONTH in .env.
 */
return [
    'matches_per_month' => (float) env('BILLING_MATCHES_PER_MONTH', 5),
];
