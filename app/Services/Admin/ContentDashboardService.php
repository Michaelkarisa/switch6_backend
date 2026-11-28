<?php

namespace App\Services\Admin;

use App\Models\Club;
use App\Models\League;
use App\Models\MatchModel;
use App\Models\Player;
use App\Models\Referee;
use App\Models\User;

/** The content admin's home: football data volume, what's live, and what needs tidying. */
class ContentDashboardService
{
    public function overview(): array
    {
        $statuses = MatchModel::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $row = fn (MatchModel $m) => [
            'id' => $m->id, 'home' => $m->homeClub?->name ?? '—', 'away' => $m->awayClub?->name ?? '—',
            'league' => $m->league?->name, 'status' => $m->status, 'date' => $m->match_date?->toDateTimeString(),
            'score' => "{$m->home_score}-{$m->away_score}",
        ];

        $with = ['homeClub:id,name', 'awayClub:id,name', 'league:id,name'];

        return [
            'counts' => [
                'matches' => (int) $statuses->sum(), 'clubs' => Club::count(), 'leagues' => League::count(),
                'players' => Player::count(), 'referees' => Referee::count(),
                'broadcasters' => User::where('role', 'broadcaster')->count(),
            ],
            'matches' => [
                'live' => (int) ($statuses['live'] ?? 0), 'scheduled' => (int) ($statuses['scheduled'] ?? 0),
                'completed' => (int) ($statuses['completed'] ?? 0), 'cancelled' => (int) ($statuses['cancelled'] ?? 0),
                'live_now'  => MatchModel::with($with)->where('status', 'live')->limit(6)->get()->map($row)->all(),
                'next_up'   => MatchModel::with($with)->where('status', 'scheduled')->where('match_date', '>=', now())->orderBy('match_date')->limit(6)->get()->map($row)->all(),
            ],
            'this_week' => [
                'matches' => MatchModel::where('created_at', '>=', now()->subDays(7))->count(),
                'clubs'   => Club::where('created_at', '>=', now()->subDays(7))->count(),
                'leagues' => League::where('created_at', '>=', now()->subDays(7))->count(),
                'players' => Player::where('created_at', '>=', now()->subDays(7))->count(),
            ],
            // Things worth fixing: incomplete data the audience will notice.
            'attention' => [
                'clubs_without_logo'      => Club::whereNull('logo_url')->count(),
                'players_without_photo'   => Player::whereNull('profile_url')->count(),
                'upcoming_without_referee' => MatchModel::where('status', 'scheduled')->whereNull('referee_id')->count(),
                'leagues_without_matches' => League::doesntHave('matches')->count(),
                'clubs_without_players'    => Club::doesntHave('players')->count(),
            ],
            'top_leagues' => League::withCount('matches')->orderByDesc('matches_count')->limit(5)->get(['id', 'name', 'region'])
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'region' => $l->region, 'matches' => $l->matches_count])->all(),
            'recent' => [
                'clubs'   => Club::latest()->limit(5)->get(['id', 'name', 'created_at'])->all(),
                'leagues' => League::latest()->limit(5)->get(['id', 'name', 'created_at'])->all(),
            ],
        ];
    }
}
