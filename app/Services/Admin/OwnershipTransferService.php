<?php

namespace App\Services\Admin;

use App\Models\Club;
use App\Models\League;
use App\Models\MatchModel;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Content admins settle ownership disputes by moving the author of a club, league or match to another broadcaster.
 * One code path for all three: the new owner must be an active broadcaster, the reason is mandatory and audited,
 * and both the old and the new owner are told.
 */
class OwnershipTransferService
{
    public function __construct(private AuditLogService $audit, private NotificationService $notifications) {}

    /** @return array{type: string, id: string, name: string, old_author_id: ?string, new_author_id: string} */
    public function transfer(Model $subject, string $newAuthorId, string $reason, ?Request $request = null): array
    {
        $newOwner = User::query()->where('id', $newAuthorId)->where('role', 'broadcaster')->where('status', 'active')->first();
        if (! $newOwner) {
            throw ValidationException::withMessages(['author_id' => 'The new owner must be an active broadcaster.']);
        }

        $oldId = $subject->author_id;
        if ($oldId === $newOwner->id) {
            throw ValidationException::withMessages(['author_id' => 'That broadcaster already owns this.']);
        }

        [$type, $label] = $this->describe($subject);

        DB::transaction(function () use ($subject, $newOwner) {
            $subject->forceFill(['author_id' => $newOwner->id])->save();
            // A club's "selected editors" were chosen by the previous owner; the new owner decides afresh.
            if ($subject instanceof Club && method_exists($subject, 'editors')) {
                $subject->editors()->detach();
            }
        });

        $this->audit->log("admin_{$type}_ownership_transferred", "{$type}s", "Admin transferred ownership of {$type}: {$label}",
            ['id' => $subject->getKey(), 'old_author' => $oldId, 'new_author' => $newOwner->id, 'reason' => $reason],
            $subject, $request);

        if ($oldId && ($old = User::find($oldId))) {
            $this->notifications->notifyUser($old, [
                'type' => "{$type}.ownership_removed", 'kind' => 'alert', 'title' => 'Ownership changed',
                'message' => "You no longer own the {$type} “{$label}”. Reason: {$reason}", 'email' => true,
            ]);
        }
        $this->notifications->notifyUser($newOwner, [
            'type' => "{$type}.ownership_received", 'kind' => 'success', 'title' => 'You now own a ' . $type,
            'message' => "You are now the owner of the {$type} “{$label}”.", 'email' => true,
        ]);

        return ['type' => $type, 'id' => (string) $subject->getKey(), 'name' => $label, 'old_author_id' => $oldId, 'new_author_id' => $newOwner->id];
    }

    private function describe(Model $m): array
    {
        return match (true) {
            $m instanceof Club       => ['club', (string) $m->name],
            $m instanceof League     => ['league', (string) ($m->name ?? $m->base_name)],
            $m instanceof MatchModel => ['match', trim(($m->homeClub->name ?? 'Home') . ' vs ' . ($m->awayClub->name ?? 'Away'))],
            default                  => ['item', (string) $m->getKey()],
        };
    }
}
