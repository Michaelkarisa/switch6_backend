<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds every application table. System tables (cache, jobs, sessions, password reset tokens, idempotency
 * keys, audit logs, personal access tokens, roles/permissions pivots) are left to the framework and to
 * real use, apart from the roles and permissions AdminSeeder creates.
 *
 * Authors are never hard-coded: each seeder asks for a random user OF THE RIGHT ROLE
 * (see Concerns/PicksSeedUsers), so matches, clubs, leagues, players and self ads belong to
 * broadcasters, while campaigns, bids and league sponsorship belong to advertisers.
 *
 * Order follows foreign keys:
 *   roles, users (+ settings, advertiser profiles)
 *   -> referees, clubs (+ editors), leagues, club managers, players (+ history)
 *   -> matches (+ lineups, views, possession) -> scorers -> cards
 *   -> plans -> subscriptions (+ payments, transactions)
 *   -> advertisements -> match bids, league bids -> ad events -> ad revenue
 *   -> streams (+ events, audience), ranks, shared lineups, notifications
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // Accounts
            AdminSeeder::class,
            UserSeeder::class,
            SettingSeeder::class,
            LoginSeeder::class,

            // Football data (broadcaster-owned)
            RefereeSeeder::class,
            ClubSeeder::class,
            ClubEditorSeeder::class,
            LeagueSeeder::class,
            ClubManagerSeeder::class,
            PlayerSeeder::class,
            PlayerHistorySeeder::class,
            MatchSeeder::class,
            ScorerSeeder::class,
            PlayerCardSeeder::class,

            // Billing
            PlanSeeder::class,
            SubscriptionSeeder::class,

            // Advertising (advertiser-owned, plus broadcaster self ads on their own matches)
            AdvertisementSeeder::class,
            MatchBidSeeder::class,
            LeagueBidSeeder::class,

            // Live-stream data: sessions, goals/cards and ad plays (ads are stream events), audience samples
            StreamSeeder::class,
            MatchAdRevenueSeeder::class,
            BroadcasterRankSeeder::class,
            ShareLineupSeeder::class,
            NotificationSeeder::class,
        ]);
    }
}
