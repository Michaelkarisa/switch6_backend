<?php

namespace App\Services;

use App\Models\MatchModel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Flagging a match for misconduct (content admins).
 * A flagged match earns its broadcaster no ad revenue: the broadcaster's share is moved to `withheld_amount`.
 * Clearing the flag (e.g. after an appeal) gives it back. Flagging a league fixture flags the broadcasters' matches that
 * belong to it too, because the misconduct happened in the league match they all show.
 */
class MatchFlagService
{
    public function __construct(private MatchRevenueService $revenue, private AuditLogService $audit, private NotificationService $notifications) {}

    /** @return list<MatchModel> every match whose flag changed */
    public function flag(MatchModel $match, User $admin, string $reason, ?Request $request = null): array
    {
        if ($match->flagged_at) {
            throw ValidationException::withMessages(['match' => ['This match is already flagged.']]);
        }
        // Flags are decided on the finished match, after its ads have played. Never before or during it.
        if ($match->status !== 'completed') {
            throw ValidationException::withMessages(['match' => ['A match can only be flagged after it has been completed.']]);
        }

        return $this->apply($match, $admin, $reason, true, $request);
    }

    /** @return list<MatchModel> */
    public function clear(MatchModel $match, User $admin, string $note, ?Request $request = null): array
    {
        if (! $match->flagged_at) {
            throw ValidationException::withMessages(['match' => ['This match is not flagged.']]);
        }

        return $this->apply($match, $admin, $note, false, $request);
    }

    private function apply(MatchModel $match, User $admin, string $reason, bool $flag, ?Request $request): array
    {
        $targets = collect([$match]);
        if ($match->is_league_fixture) {
            $targets = $targets->merge(MatchModel::where('league_match_id', $match->id)->get());
        }

        DB::transaction(function () use ($targets, $admin, $reason, $flag) {
            foreach ($targets as $m) {
                $m->forceFill($flag
                    ? ['flagged_at' => now(), 'flag_reason' => $reason, 'flagged_by' => $admin->id]
                    : ['flagged_at' => null, 'flag_reason' => null, 'flagged_by' => null])->save();
                $this->revenue->recomputeForMatch($m);      // moves the broadcaster's share to / from withheld
            }
        });

        foreach ($targets as $m) {
            $m->loadMissing(['homeClub:id,name', 'awayClub:id,name']);
            $name = ($m->homeClub->name ?? 'Home') . ' vs ' . ($m->awayClub->name ?? 'Away');

            $this->audit->log($flag ? 'admin_match_flagged' : 'admin_match_flag_cleared', 'matches',
                ($flag ? 'Admin flagged match for misconduct: ' : 'Admin cleared a match flag: ') . $name,
                ['match_id' => $m->id, 'reason' => $reason], $m, $request);

            if ($m->author_id && ($author = User::find($m->author_id))) {
                $this->notifications->notifyUser($author, $flag ? [
                    'type' => 'match.flagged', 'kind' => 'alert', 'title' => 'Your match was flagged',
                    'message' => "{$name} was flagged for misconduct, so it earns no ad revenue. Reason: {$reason}. If you think this is wrong, email legal@dimbacast.io within 30 days.", 'match_id' => $m->id, 'email' => true,
                ] : [
                    'type' => 'match.flag_cleared', 'kind' => 'success', 'title' => 'Match flag cleared',
                    'message' => "The flag on {$name} was cleared. Ad revenue for this match is restored.", 'match_id' => $m->id,
                ]);
            }
        }

        return $targets->all();
    }
}
