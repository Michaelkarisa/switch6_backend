<?php

namespace App\Services;

use App\Models\League;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeagueService
{
    private const CACHE_KEY = 'leagues:list';
    private const CACHE_TTL = 600;

    public function __construct(private AuditLogService $audit, private ImageStorageService $images) {}

    public function list(?string $search = null)
    {
        if ($search === null) {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => League::query()->orderBy('name')->get());
        }

        return League::query()
            ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('short_name', 'like', "%{$search}%")->orWhere('base_name', 'like', "%{$search}%"))
            ->orderBy('name')
            ->get();
    }

    /** @param array<string,mixed> $files uploaded files: logo, animated_logo */
    public function create(array $data, array $files = []): League
    {
        $base      = trim($data['leaguename']);
        $season    = trim($data['season']);
        $baseShort = $data['short_name'] ?? null;
        $this->assertSeasonFree($base, $season);

        $data = $this->images->apply($data, $files, ['logo' => 'logo_url', 'animated_logo' => 'animated_logo_url'], 'leagues');
        unset($data['leaguename'], $data['short_name']);

        $data['country'] = $data['country'] ?? 'Kenya';

        $league = League::create($data + $this->names($base, $season, $baseShort) + [
            'slug' => Str::slug(League::fullName($base, $season)) . '-' . strtolower(Str::random(5)),
        ]);

        $this->audit->log('created', 'leagues', 'League created', ['league_id' => $league->id], $league);
        Cache::forget(self::CACHE_KEY);

        return $league;
    }

    public function update(League $league, array $data, array $files = []): League
    {
        $base   = isset($data['leaguename']) ? trim($data['leaguename']) : $league->base_name;
        $season = isset($data['season']) ? trim($data['season']) : $league->season;
        $short  = array_key_exists('short_name', $data) ? $data['short_name'] : $league->base_short_name;

        if ($base !== $league->base_name || $season !== $league->season) {
            $this->assertSeasonFree($base, $season, $league->id);
        }

        $data = $this->images->apply($data, $files, ['logo' => 'logo_url', 'animated_logo' => 'animated_logo_url'], 'leagues', $league);
        unset($data['leaguename'], $data['short_name']);

        $league->update($data + $this->names($base, $season, $short));
        $this->audit->log('updated', 'leagues', 'League updated', ['league_id' => $league->id], $league);
        Cache::forget(self::CACHE_KEY);

        return $league->fresh();
    }

    /** name = base + season; short_name = base short + season (null when no short name was given). */
    private function names(string $base, string $season, ?string $baseShort): array
    {
        $baseShort = $baseShort !== null && trim($baseShort) !== '' ? trim($baseShort) : null;

        return [
            'base_name'       => $base,
            'season'          => $season,
            'name'            => League::fullName($base, $season),
            'base_short_name' => $baseShort,
            'short_name'      => $baseShort ? League::fullName($baseShort, $season) : null,
        ];
    }

    /** The same competition can't have the same season twice. */
    private function assertSeasonFree(string $base, string $season, ?string $ignoreId = null): void
    {
        $exists = League::where('base_name', $base)->where('season', $season)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();

        if ($exists) {
            throw ValidationException::withMessages(['season' => ["{$base} {$season} already exists."]]);
        }
    }

    public function findByIdentifier(string $identifier): ?League
    {
        return League::where('id', $identifier)
            ->orWhere('slug', $identifier)
            ->orWhere('name', $identifier)
            ->orWhere('base_name', $identifier)
            ->first();
    }
}
