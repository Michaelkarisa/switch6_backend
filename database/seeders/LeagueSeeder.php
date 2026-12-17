<?php

namespace Database\Seeders;

use App\Models\League;
use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Leagues, each owned by a random broadcaster. The stored name is the base name plus the season
 * ("Football Kenya Federation Shield Cup 2026/2027"), exactly as the create-league form builds it.
 */
class LeagueSeeder extends Seeder
{
    use PicksSeedUsers;

    public function run(): void
    {
        // [base name, base short name, season, type, region, tier, teams, start, end, description]
        // League bidding closes when a league starts, so one league has already started (bidding closed) and two are
        // still to come (bidding open), which gives both states to look at in development.
        $defs = [
            ['Football Kenya Federation Premier League', 'FKF Premier League', '2026/2027', 'League', 'National', 1, 18, '-2 months', '+8 months', 'Kenya’s top division.'],
            ['Football Kenya Federation Shield Cup',     'FKF Shield Cup',     '2026',      'Cup',    'National', null, 32, '+2 weeks', '+5 months', 'The knockout cup for clubs across the country.'],
            ['Football Kenya Federation Division One',   'FKF Division One',   '2026/2027', 'League', 'Nairobi',  2, 20, '+5 weeks', '+8 months', 'Second tier, Nairobi zone.'],
        ];

        $rows = [];
        foreach ($defs as [$base, $short, $season, $type, $region, $tier, $teams, $start, $end, $desc]) {
            $rows[] = [
                'id'              => (string) Str::uuid(),
                'base_name'       => $base,
                'season'          => $season,
                'name'            => League::fullName($base, $season),
                'base_short_name' => $short,
                'short_name'      => League::fullName($short, $season),
                'slug'            => Str::slug(League::fullName($base, $season)) . '-' . Str::lower(Str::random(5)),
                'type'            => $type,
                'region'          => $region,
                'country'         => 'Kenya',
                'tier'            => $tier,
                'teams_count'     => $teams,
                'start_date'      => now()->modify($start)->toDateString(),
                'end_date'        => now()->modify($end)->toDateString(),
                'description'     => $desc,
                'logo_url'        => null,
                'animated_logo_url' => null,
                'author_id'       => $this->broadcasterId(),
                'timestamp'       => now(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ];
        }

        DB::table('leagues')->insert($rows);
    }
}
