<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One preferences row per user (what /user/settings reads and writes). */
class SettingSeeder extends Seeder
{
    public function run(): void
    {
        $rows = DB::table('users')->pluck('id')->map(fn ($userId) => [
            'id'                  => (string) Str::uuid(),
            'user_id'             => $userId,
            'match_notifications' => random_int(1, 10) > 2,
            'email_notifications' => random_int(1, 10) > 3,
            'lineup_auto_save'    => random_int(1, 10) > 2,
            'theme'               => collect(['light', 'dark', 'night'])->random(),
            'language'            => 'en',
            'timezone'            => 'Africa/Nairobi',
            'created_at'          => now(),
            'updated_at'          => now(),
        ])->all();

        DB::table('settings')->insert($rows);
    }
}
