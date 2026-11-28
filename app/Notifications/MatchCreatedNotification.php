<?php

namespace App\Notifications;

use App\Models\MatchModel;

/**
 * Built from the MatchModel itself (not a formatted array), so there are no fragile string keys like
 * 'homeTeam.name' to go missing. Team and league names come from the loaded relations.
 */
class MatchCreatedNotification extends LoggedNotification
{
    public function __construct(public MatchModel $match) {}

    public function payload(): array
    {
        $m = $this->match->loadMissing(['homeClub:id,name', 'awayClub:id,name', 'league:id,name']);

        return [
            'type'       => 'match.created',
            'kind'       => 'match',
            'title'      => 'New match created',
            'message'    => trim(($m->homeClub?->name ?? '—') . ' vs ' . ($m->awayClub?->name ?? '—')) . ' has been scheduled.',
            'match_id'   => $m->id,
            'status'     => $m->status,
            'match_date' => $m->match_date?->toDateTimeString(),
            'home_team'  => $m->homeClub?->name,
            'away_team'  => $m->awayClub?->name,
            'league_id'  => $m->league_id,
            'league'     => $m->league?->name,
        ];
    }
}
