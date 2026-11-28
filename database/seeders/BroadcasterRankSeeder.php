<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Weekly ranking snapshots, broadcasters only. */
class BroadcasterRankSeeder extends Seeder
{
    use PicksSeedUsers;

    public function run(): void
    {
        $rows = [];
        foreach ($this->userIds('broadcaster') as $id) {
            $points = random_int(10, 400) / 10;
            foreach (range(3, 0) as $weeksAgo) {
                $points += random_int(-20, 60) / 10;
                $rows[] = ['id' => (string) Str::uuid(), 'broadcaster_id' => $id, 'points' => max(0, round($points, 4)), 'created_at' => now()->subWeeks($weeksAgo)];
            }
        }

        DB::table('broadcaster_ranks')->insert($rows);
    }
}
