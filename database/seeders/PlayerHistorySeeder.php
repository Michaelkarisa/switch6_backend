<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every player gets an open spell at their current club. About a third also have an earlier, closed spell
 * at a different club (the transfer that brought them here), so the history tab has something to show.
 */
class PlayerHistorySeeder extends Seeder
{
    use PicksSeedUsers;

    public function run(): void
    {
        $clubIds = DB::table('clubs')->pluck('id')->all();
        $owners  = DB::table('clubs')->pluck('author_id', 'id');
        $rows    = [];

        foreach (DB::table('players')->get(['id', 'club_id', 'author_id']) as $p) {
            $joined = now()->subMonths(random_int(2, 30));
            $rows[] = $this->row($p->id, $p->club_id, $p->author_id ?? $owners[$p->club_id] ?? $this->broadcasterId(), $joined, null, null);

            if (random_int(1, 3) === 1 && count($clubIds) > 1) {
                $previous = $this->oneOf(array_values(array_diff($clubIds, [$p->club_id])));
                $left     = (clone $joined);
                $rows[]   = $this->row($p->id, $previous, $owners[$previous] ?? $this->broadcasterId(), $left->copy()->subMonths(random_int(6, 36)), $left, 'Transfer');
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('player_history')->insert($chunk);
        }
    }

    private function row(string $playerId, ?string $clubId, ?string $authorId, $joined, $left, ?string $note): array
    {
        return [
            'id' => (string) Str::uuid(), 'player_id' => $playerId, 'club_id' => $clubId, 'author_id' => $authorId,
            'joined_at' => $joined, 'left_at' => $left, 'note' => $note, 'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
