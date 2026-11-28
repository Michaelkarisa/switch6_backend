<?php

namespace App\Services;

use App\Models\Club;
use App\Models\League;
use App\Models\MatchModel;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * League fixtures.
 *
 *  1. The league manager (the league's author) creates the fixture: the official league match.
 *  2. A broadcaster's match for one of the two clubs is auto-created for each club's owner, referencing the fixture,
 *     so nobody has to create it again. Broadcasters who create a match by hand may also reference an existing
 *     fixture (same league, same date and time, same clubs); that is optional.
 *  3. As linked matches complete, the fixture's score becomes the average of their scores and, once every linked
 *     match is finished, the fixture is completed too.
 */
class LeagueFixtureService
{
    public function __construct(private NotificationService $notifications) {}

    /* ── Validation ─────────────────────────────────────────────── */

    /** Only the league's own manager (or an admin) can create fixtures for it. */
    public function assertCanCreateFixture(array $data, ?string $authorId): void
    {
        if (empty($data['league_id'])) {
            throw ValidationException::withMessages(['league_id' => 'A league fixture needs a league.']);
        }
        $user = $authorId ? User::find($authorId) : null;
        $league = League::withoutGlobalScopes()->find($data['league_id']);
        if (! $league || ! $user || ($league->author_id !== $user->id && ! $user->isAnyAdmin())) {
            throw ValidationException::withMessages(['league_id' => 'Only the league’s manager can create its fixtures.']);
        }
        if (! empty($data['league_match_id'])) {
            throw ValidationException::withMessages(['league_match_id' => 'A fixture cannot reference another fixture.']);
        }
    }

    /** A broadcaster match may point at a fixture: same league, same minute, same two clubs, one per broadcaster. */
    public function assertValidReference(array $data, ?string $authorId): MatchModel
    {
        $fixture = MatchModel::where('id', $data['league_match_id'])->where('is_league_fixture', true)->first();
        if (! $fixture) {
            throw ValidationException::withMessages(['league_match_id' => 'That league match does not exist.']);
        }
        if (($data['league_id'] ?? null) !== $fixture->league_id) {
            throw ValidationException::withMessages(['league_match_id' => 'That league match belongs to a different league.']);
        }
        if (! Carbon::parse($data['match_date'])->equalTo($fixture->match_date)) {
            throw ValidationException::withMessages(['league_match_id' => 'The date and time must match the league match exactly.']);
        }
        if ($data['home_club_id'] !== $fixture->home_club_id || $data['away_club_id'] !== $fixture->away_club_id) {
            throw ValidationException::withMessages(['league_match_id' => 'The clubs must match the league match.']);
        }
        if ($authorId && MatchModel::where('league_match_id', $fixture->id)->where('author_id', $authorId)->exists()) {
            throw ValidationException::withMessages(['league_match_id' => 'You already have a match for this league match.']);
        }

        return $fixture;
    }

    /* ── Lookup for the "create match" form ─────────────────────── */

    /**
     * Fixtures of a league at exactly this date and time (to the minute), optionally narrowed to two clubs.
     * @return Collection<int, array<string,mixed>>
     */
    public function lookup(League $league, Carbon $at, ?string $homeClubId, ?string $awayClubId, ?string $forUserId): Collection
    {
        $mine = $forUserId
            ? MatchModel::whereNotNull('league_match_id')->where('author_id', $forUserId)->pluck('league_match_id')->all()
            : [];

        return MatchModel::query()->with(['homeClub:id,name,logo_url', 'awayClub:id,name,logo_url'])
            ->where('is_league_fixture', true)->where('league_id', $league->id)
            ->whereBetween('match_date', [$at->copy()->startOfMinute(), $at->copy()->endOfMinute()])
            ->when($homeClubId, fn ($q) => $q->where('home_club_id', $homeClubId))
            ->when($awayClubId, fn ($q) => $q->where('away_club_id', $awayClubId))
            ->orderBy('match_date')->get()
            ->map(fn (MatchModel $f) => [
                'id'             => $f->id,
                'date'           => $f->match_date->toIso8601String(),
                'venue'          => $f->venue,
                'status'         => $f->status,
                'home'           => ['id' => $f->home_club_id, 'name' => $f->homeClub->name ?? 'Home', 'logo_url' => $f->homeClub->logo_url ?? null],
                'away'           => ['id' => $f->away_club_id, 'name' => $f->awayClub->name ?? 'Away', 'logo_url' => $f->awayClub->logo_url ?? null],
                'already_linked' => in_array($f->id, $mine, true),
            ]);
    }

    /* ── Auto-created broadcaster matches ───────────────────────── */

    /**
     * One match per distinct club owner (a broadcaster who owns both clubs gets one), each referencing the fixture.
     * @return list<MatchModel>
     */
    public function generateClubMatches(MatchModel $fixture): array
    {
        $fixture->loadMissing(['homeClub', 'awayClub']);
        $owners = collect([$fixture->homeClub?->author_id, $fixture->awayClub?->author_id])->filter()->unique();
        $users = User::whereIn('id', $owners)->where('role', 'broadcaster')->where('status', 'active')->get();

        $created = [];
        foreach ($users as $user) {
            if (MatchModel::where('league_match_id', $fixture->id)->where('author_id', $user->id)->exists()) continue;

            $created[] = MatchModel::create([
                'league_id'      => $fixture->league_id,
                'league_match_id'=> $fixture->id,
                'home_club_id'   => $fixture->home_club_id,
                'away_club_id'   => $fixture->away_club_id,
                'referee_id'     => $fixture->referee_id,
                'referee'        => $fixture->referee,
                'author_id'      => $user->id,
                'match_date'     => $fixture->match_date,
                'status'         => 'scheduled',
                'venue'          => $fixture->venue,
                'home_formation' => $fixture->home_formation ?: '4-4-2',
                'away_formation' => $fixture->away_formation ?: '4-4-2',
                'type'           => $user->game_type,
                'slug'           => Str::limit("{$fixture->homeClub->name}&VS&{$fixture->awayClub->name}&" . now()->toDateTimeString(), 200, '') . '&' . Str::lower(Str::random(5)),
            ]);
        }

        foreach ($created as $m) {
            $this->notifications->notifyUser(User::find($m->author_id), [
                'type' => 'league.fixture_match_created', 'kind' => 'info', 'title' => 'League match added for you',
                'message' => "{$fixture->homeClub->name} vs {$fixture->awayClub->name} was scheduled by the league. Your match was created automatically.",
                'match_id' => $m->id,
            ]);
        }

        return $created;
    }

    /* ── Score sync ─────────────────────────────────────────────── */

    /** Called when a linked match changes status. Cheap: touches one fixture. */
    public function syncFor(MatchModel $match): void
    {
        $fixtureId = $match->is_league_fixture ? $match->id : $match->league_match_id;
        if ($fixtureId) {
            $this->sync((string) $fixtureId);
        }
    }

    /** Safety net for the scheduler: re-sync every fixture that still has unsynced linked matches. */
    public function syncAll(): int
    {
        $ids = MatchModel::whereNotNull('league_match_id')->where('status', 'completed')->distinct()->pluck('league_match_id');
        foreach ($ids as $id) {
            $this->sync((string) $id);
        }

        return $ids->count();
    }

    /** Fixture score = rounded average of the completed linked matches; completed once all linked matches are finished. */
    public function sync(string $fixtureId): void
    {
        DB::transaction(function () use ($fixtureId) {
            $fixture = MatchModel::where('id', $fixtureId)->where('is_league_fixture', true)->lockForUpdate()->first();
            if (! $fixture) return;

            $linked = MatchModel::where('league_match_id', $fixtureId)->get();
            $done = $linked->where('status', 'completed');
            if ($done->isEmpty()) return;

            // home_score / away_score on a match are derived from its goals, so read them through the model.
            $home = (int) round($done->avg(fn (MatchModel $m) => $m->home_score));
            $away = (int) round($done->avg(fn (MatchModel $m) => $m->away_score));
            $allFinished = $linked->every(fn (MatchModel $m) => in_array($m->status, ['completed', 'cancelled'], true));

            $fixture->forceFill([
                'home_score' => $home,
                'away_score' => $away,
                'status'     => $allFinished ? 'completed' : ($fixture->status === 'scheduled' ? 'live' : $fixture->status),
            ])->save();
        });
    }
}
