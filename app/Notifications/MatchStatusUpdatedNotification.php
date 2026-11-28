<?php

namespace App\Notifications;

use App\Models\MatchModel;

class MatchStatusUpdatedNotification extends LoggedNotification
{
    public function __construct(public MatchModel $match, public ?string $oldStatus, public string $newStatus) {}

    public function payload(): array
    {
        $m = $this->match->loadMissing(['homeClub:id,name', 'awayClub:id,name']);

        return [
            'type'       => 'match.status.updated',
            'kind'       => $this->newStatus === 'live' ? 'live' : 'match',
            'title'      => $this->newStatus === 'live' ? 'Match is live' : 'Match status updated',
            'message'    => trim(($m->homeClub?->name ?? '—') . ' vs ' . ($m->awayClub?->name ?? '—')) . " is now {$this->newStatus}.",
            'match_id'   => $m->id,
            'old_status' => $this->oldStatus,
            'new_status' => $this->newStatus,
            'match_date' => $m->match_date?->toDateTimeString(),
        ];
    }
}
