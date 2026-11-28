<?php

namespace Database\Seeders\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Picks a random user of the RIGHT kind for whatever is being seeded, so data is never authored by
 * someone who couldn't have created it: matches, clubs, leagues, players, referees and self ads belong to
 * broadcasters; campaigns, bids and league sponsorship belong to advertisers.
 */
trait PicksSeedUsers
{
    /** @var array<string, list<string>> */
    private array $seedUserPool = [];

    /** @return list<string> */
    protected function userIds(string $role): array
    {
        return $this->seedUserPool[$role] ??= DB::table('users')->where('role', $role)->pluck('id')->all();
    }

    protected function broadcasterId(): string
    {
        return $this->pick($this->userIds('broadcaster'), 'broadcaster');
    }

    protected function advertiserId(): string
    {
        return $this->pick($this->userIds('advertiser'), 'advertiser');
    }

    /** A different broadcaster from the ones given (falls back to any if there is no other). */
    protected function otherBroadcasterId(string ...$exclude): string
    {
        $others = array_values(array_diff($this->userIds('broadcaster'), $exclude));

        return $others ? $others[array_rand($others)] : $this->broadcasterId();
    }

    /** @param list<string> $ids */
    private function pick(array $ids, string $role): string
    {
        if ($ids === []) {
            throw new \RuntimeException("No {$role} users exist. Run UserSeeder before this seeder.");
        }

        return $ids[array_rand($ids)];
    }

    /** Random element of a list. */
    protected function oneOf(array $items): mixed
    {
        return $items[array_rand($items)];
    }
}
