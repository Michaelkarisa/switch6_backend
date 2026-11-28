<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Clubs whose owner chose "me and selected broadcasters" get 1-3 other broadcasters as editors. */
class ClubEditorSeeder extends Seeder
{
    use PicksSeedUsers;

    public function run(): void
    {
        $rows = [];

        foreach (DB::table('clubs')->where('edit_policy', 'selected')->get(['id', 'author_id']) as $club) {
            $pool = array_values(array_diff($this->userIds('broadcaster'), [$club->author_id]));
            shuffle($pool);

            foreach (array_slice($pool, 0, random_int(1, 3)) as $editorId) {
                $rows[] = [
                    'id' => (string) Str::uuid(), 'club_id' => $club->id, 'user_id' => $editorId,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }

        if ($rows) {
            DB::table('club_editors')->insert($rows);
        }
    }
}
