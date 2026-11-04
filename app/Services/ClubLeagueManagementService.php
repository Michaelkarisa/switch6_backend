<?php

namespace App\Services;

use App\Models\Club;
use App\Models\ClubManager;
use App\Models\League;
use App\Models\MatchModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Owner-scoped club & league management.
 * Ownership is the `author_id` column; transferring ownership = changing it.
 */
class ClubLeagueManagementService
{
    public function __construct(private AuditLogService $audit) {}

    /* ── Authorization ─────────────────────────────────────────── */

    public function isAdmin(User $user): bool
    {
        return $user->hasRole('admin') || $user->hasRole('superadmin');
    }

    /** Owner or admin, otherwise 403. */
    public function assertCanManage(Model $model, User $user): void
    {
        if ($this->isAdmin($user) || $model->author_id === $user->id) {
            return;
        }

        abort(response()->json([
            'success' => false,
            'message' => 'You do not own this ' . strtolower(class_basename($model)) . '.',
            'data'    => null,
        ], 403));
    }

    /** New owner must exist and be a broadcaster. */
    private function assertValidNewOwner(string $newOwnerId): void
    {
        $owner = User::find($newOwnerId);

        if (! $owner || ! $owner->hasRole('broadcaster', 'api')) {
            abort(response()->json([
                'success' => false,
                'message' => 'The new owner must be an existing broadcaster.',
                'data'    => null,
            ], 422));
        }
    }

    /* ── Lists ─────────────────────────────────────────────────── */

    public function clubsFor(User $user): Collection
    {
        return Club::where('author_id', $user->id)
            ->withCount(['players', 'managers'])
            ->orderBy('name')
            ->get();
    }

    public function leaguesFor(User $user): Collection
    {
        return League::where('author_id', $user->id)
            ->withCount('matches')
            ->orderBy('name')
            ->get();
    }

    /* ── Updates / transfer / delete ───────────────────────────── */

    public function updateClub(Club $club, array $data, User $user): Club
    {
        $this->assertCanManage($club, $user);
        $transferred = $this->applyOwnerChange($club, $data);

        $club->update($data);
        $this->audit->log($transferred ? 'ownership_transferred' : 'updated', 'clubs',
            $transferred ? 'Club ownership transferred' : 'Club updated',
            ['club_id' => $club->id], $club);

        Cache::forget('clubs:list');
        return $club->fresh();
    }

    public function updateLeague(League $league, array $data, User $user): League
    {
        $this->assertCanManage($league, $user);
        $transferred = $this->applyOwnerChange($league, $data);

        $league->update($data);
        $this->audit->log($transferred ? 'ownership_transferred' : 'updated', 'leagues',
            $transferred ? 'League ownership transferred' : 'League updated',
            ['league_id' => $league->id], $league);

        Cache::forget('leagues:list');
        return $league->fresh();
    }

    private function applyOwnerChange(Model $model, array $data): bool
    {
        if (empty($data['author_id']) || $data['author_id'] === $model->author_id) {
            return false;
        }
        $this->assertValidNewOwner($data['author_id']);
        return true;
    }

    public function deleteLeague(League $league, User $user): void
    {
        $this->assertCanManage($league, $user);

        if ($league->matches()->exists()) {
            abort(response()->json([
                'success' => false,
                'message' => 'Cannot delete a league that has matches. Delete or reassign the matches first.',
                'data'    => null,
            ], 409));
        }

        $id = $league->id;
        $league->delete();
        $this->audit->log('deleted', 'leagues', 'League deleted', ['league_id' => $id]);
        Cache::forget('leagues:list');
    }

    /* ── Club managers ─────────────────────────────────────────── */

    public function addManager(array $data, User $user): ClubManager
    {
        $club = Club::findOrFail($data['club_id']);
        $this->assertCanManage($club, $user);

        $manager = ClubManager::create([...$data, 'author_id' => $user->id, 'role' => $data['role'] ?? 'manager']);
        $this->audit->log('created', 'club_managers', 'Club manager added',
            ['club_id' => $club->id, 'manager_id' => $manager->id], $manager);

        Cache::forget('clubs:list');
        return $manager;
    }

    public function removeManager(ClubManager $manager, User $user): void
    {
        $club = $manager->club;
        $this->assertCanManage($club ?? $manager, $user);

        $id = $manager->id;
        $manager->delete();
        $this->audit->log('deleted', 'club_managers', 'Club manager removed', ['manager_id' => $id]);
        Cache::forget('clubs:list');
    }

    /* ── Club view: roster + performance ───────────────────────── */

    public function clubOverview(Club $club): array
    {
        $club->load(['players', 'managers']);

        $matches = MatchModel::with(['homeClub:id,name', 'awayClub:id,name', 'league:id,name,short_name'])
            ->where(fn ($q) => $q->where('home_club_id', $club->id)->orWhere('away_club_id', $club->id))
            ->orderBy('match_date')
            ->get();

        $p = ['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'goals_for' => 0, 'goals_against' => 0, 'points' => 0];
        $form = [];

        foreach ($matches->where('status', 'completed') as $m) {
            $home = $m->home_club_id === $club->id;
            $gf   = (int) ($home ? $m->home_score : $m->away_score);
            $ga   = (int) ($home ? $m->away_score : $m->home_score);

            $p['played']++;
            $p['goals_for']     += $gf;
            $p['goals_against'] += $ga;

            if ($gf > $ga)      { $p['won']++;   $p['points'] += 3; $form[] = 'W'; }
            elseif ($gf === $ga) { $p['drawn']++; $p['points'] += 1; $form[] = 'D'; }
            else                 { $p['lost']++;                     $form[] = 'L'; }
        }

        $p['goal_difference'] = $p['goals_for'] - $p['goals_against'];
        $p['win_rate']        = $p['played'] ? (int) round($p['won'] / $p['played'] * 100) : 0;
        $p['form']            = array_slice($form, -5);

        return [
            'club'               => $club->only(['id', 'name', 'display_name', 'city', 'stadium', 'founded_year', 'jersey_color', 'logo_url']),
            'players'            => $club->players->values(),
            'managers'           => $club->managers->values(),
            'players_count'      => $club->players->count(),
            'managers_count'     => $club->managers->count(),
            'matches_total'      => $matches->count(),
            'performance'        => $p,
            'recent_matches'     => $matches->sortByDesc('match_date')->take(15)->map(fn ($m) => $this->matchRow($m))->values(),
        ];
    }

    /* ── League view: summary + standings ──────────────────────── */

    public function leagueOverview(League $league): array
    {
        $matches = MatchModel::with(['homeClub:id,name', 'awayClub:id,name', 'league:id,name,short_name'])
            ->where('league_id', $league->id)
            ->orderBy('match_date')
            ->get();

        $done  = $matches->where('status', 'completed');
        $goals = $done->sum(fn ($m) => (int) $m->home_score + (int) $m->away_score);

        $table = [];
        foreach ($done as $m) {
            foreach ([[$m->home_club_id, $m->homeClub?->name, $m->home_score, $m->away_score],
                      [$m->away_club_id, $m->awayClub?->name, $m->away_score, $m->home_score]] as [$id, $name, $gf, $ga]) {
                if (! $id) continue;
                $t = $table[$id] ?? ['id' => $id, 'name' => $name, 'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
                                     'goals_for' => 0, 'goals_against' => 0, 'points' => 0, 'form' => []];
                $gf = (int) $gf; $ga = (int) $ga;
                $t['played']++; $t['goals_for'] += $gf; $t['goals_against'] += $ga;
                if ($gf > $ga)      { $t['won']++;   $t['points'] += 3; $t['form'][] = 'W'; }
                elseif ($gf === $ga) { $t['drawn']++; $t['points'] += 1; $t['form'][] = 'D'; }
                else                 { $t['lost']++;                     $t['form'][] = 'L'; }
                $table[$id] = $t;
            }
        }

        $standings = collect($table)->map(function ($t) {
            $t['goal_difference'] = $t['goals_for'] - $t['goals_against'];
            $t['form'] = array_slice($t['form'], -5);
            return $t;
        })->sort(fn ($a, $b) =>
            [$b['points'], $b['goal_difference'], $b['goals_for'], $a['name']]
            <=> [$a['points'], $a['goal_difference'], $a['goals_for'], $b['name']]
        )->values();

        $count = fn (string $s) => $matches->where('status', $s)->count();

        return [
            'league' => $league->only(['id', 'name', 'short_name', 'type', 'logo_url']),
            'summary' => [
                'total'          => $matches->count(),
                'completed'      => $done->count(),
                'live'           => $count('live'),
                'scheduled'      => $count('scheduled'),
                'cancelled'      => $count('cancelled'),
                'goals'          => $goals,
                'avg_goals'      => $done->count() ? round($goals / $done->count(), 2) : 0,
                'completion_pct' => $matches->count() ? (int) round($done->count() / $matches->count() * 100) : 0,
            ],
            'standings' => $standings,
            'matches'   => $matches->sortByDesc('match_date')->map(fn ($m) => $this->matchRow($m))->values(),
        ];
    }

    private function matchRow(MatchModel $m): array
    {
        return [
            'id'     => $m->id,
            'slug'   => $m->slug,
            'date'   => $m->match_date?->format('Y-m-d'),
            'time'   => $m->match_date?->format('H:i'),
            'status' => $m->status,
            'league' => $m->league?->short_name ?? $m->league?->name,
            'home'   => ['id' => $m->home_club_id, 'name' => $m->homeClub?->name, 'goals' => (int) $m->home_score],
            'away'   => ['id' => $m->away_club_id, 'name' => $m->awayClub?->name, 'goals' => (int) $m->away_score],
        ];
    }
}
