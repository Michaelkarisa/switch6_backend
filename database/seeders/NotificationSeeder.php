<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * In-app notifications (what the bell polls), written for the person's own role: broadcasters hear about
 * their matches and plan, advertisers about their ads and bids, admins about things needing review.
 * Plenty for broadcasters so the 10-at-a-time "Load more" has more than one page.
 */
class NotificationSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [];

        foreach (DB::table('users')->get(['id', 'role']) as $u) {
            $items = match ($u->role) {
                'broadcaster'   => $this->broadcaster($u->id),
                'advertiser'    => $this->advertiser(),
                'admin_finance' => [['Advertiser awaiting review', 'A league sponsor application needs your approval.', 'info']],
                'admin_content' => [['New club added', 'A broadcaster created a new club.', 'info']],
                default         => [['Welcome', 'Your admin account is ready.', 'info']],
            };

            $items = array_map(fn ($n) => $n + [3 => null], $items);   // match id is optional

            foreach ($items as $i => [$title, $message, $kind, $matchId]) {
                $at = now()->subHours($i * 7 + random_int(0, 5));
                $rows[] = [
                    'id' => (string) Str::uuid(), 'type' => 'App\\Notifications\\GenericUserNotification',
                    'notifiable_type' => 'App\\Models\\User', 'notifiable_id' => $u->id,
                    'data' => json_encode(['title' => $title, 'message' => $message, 'kind' => $kind, 'match_id' => $matchId]),
                    'read_at' => $i > 3 ? $at->copy()->addHour() : null,   // older ones are already read
                    'created_at' => $at, 'updated_at' => $at,
                ];
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('notifications')->insert($chunk);
        }
    }

    /** @return list<array{0:string,1:string,2:string,3:?string}> */
    private function broadcaster(string $userId): array
    {
        $matches = DB::table('matches')->where('author_id', $userId)->orderByDesc('match_date')->limit(6)->get(['id', 'status']);
        $out = [];
        foreach ($matches as $m) {
            $out[] = $m->status === 'live'
                ? ['Match is live', 'Your match is now live.', 'live', $m->id]
                : ($m->status === 'completed'
                    ? ['Match finished', 'Your match has finished. Analytics are ready.', 'match', $m->id]
                    : ['Match scheduled', 'Your match was created.', 'match', $m->id]);
        }

        $out[] = ['Payment received', 'Your subscription payment was received.', 'success', null];
        $out[] = ['Subscription renewal', 'Your plan renews in 5 days.', 'info', null];
        $out[] = ['Lineup shared with you', 'Another broadcaster shared a lineup. Import it from Shared lineups.', 'info', null];
        $out[] = ['Free ads this month', 'You have free self ads left this month.', 'info', null];
        $out[] = ['Welcome to DimbaCast', 'Create a match to get started.', 'info', null];

        return array_map(fn ($n) => $n + [3 => null], $out);
    }

    /** @return list<array{0:string,1:string,2:string,3:?string}> */
    private function advertiser(): array
    {
        return array_map(fn ($n) => $n + [3 => null], [
            ['Payment received', 'Your ad payment was received.', 'success'],
            ['Ad approved', 'Your ad is live and can now be picked for matches.', 'success'],
            ['Bid won', 'You won a slot on an upcoming match.', 'success'],
            ['Outbid', 'Another advertiser outbid you on a slot.', 'alert'],
            ['Bid lost', 'Your bid didn’t win the slot and has been refunded.', 'info'],
            ['Welcome to DimbaCast', 'Create your first campaign to reach match audiences.', 'info'],
        ]);
    }
}
