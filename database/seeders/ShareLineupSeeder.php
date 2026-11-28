<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A broadcaster shares one of the lineups they built with another broadcaster. Some are still waiting;
 * others were imported into one of the recipient's own matches.
 */
class ShareLineupSeeder extends Seeder
{
    use PicksSeedUsers;

    public function run(): void
    {
        $rows = [];

        foreach (DB::table('matches')->whereIn('status', ['live', 'completed'])->get() as $m) {
            if (! $m->author_id || random_int(1, 2) === 1) {
                continue;
            }

            $recipient = $this->otherBroadcasterId($m->author_id);
            $club      = $this->oneOf([$m->home_club_id, $m->away_club_id]);
            $target    = DB::table('matches')->where('author_id', $recipient)->where('status', 'scheduled')->inRandomOrder()->value('id');
            $imported  = $target && random_int(1, 2) === 1;

            $rows[] = [
                'id' => (string) Str::uuid(), 'sender_id' => $m->author_id, 'recepient_id' => $recipient,
                'club_id' => $club, 'match_id' => $m->id,
                'status' => $imported ? 'imported' : 'pending',
                'imported_at' => $imported ? now()->subDays(random_int(0, 5)) : null,
                'imported_into_match_id' => $imported ? $target : null,
                'created_at' => now()->subDays(random_int(1, 12)), 'updated_at' => now(),
            ];
        }

        if ($rows) {
            DB::table('share_lineups')->insert($rows);
        }
    }
}
