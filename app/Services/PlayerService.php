<?php

namespace App\Services;

use App\Models\Club;
use App\Models\Player;
use App\Models\PlayerHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlayerService
{
    public function __construct(private AuditLogService $audit, private ImageStorageService $images) {}

    /** Throws 403 unless the club's edit policy lets this user modify its players. */
    public function assertCanEditClub(?string $clubId, User $user): void
    {
        $club = $clubId ? Club::find($clubId) : null;

        if ($club && ! $club->canBeEditedBy($user)) {
            abort(response()->json([
                'success' => false,
                'message' => "The owner of {$club->name} has not allowed you to edit its players.",
                'data'    => null,
            ], 403));
        }
    }

    public function create(array $data, array $files = []): Player
    {
        $data = $this->images->apply($data, $files, ['profile_image' => 'profile_url'], 'players');
        $data['slug'] = Str::slug($data['name']) . '-' . Str::lower(Str::random(6));

        return DB::transaction(function () use ($data) {
            $player = Player::create($data);

            if ($player->club_id) {
                PlayerHistory::create([
                    'player_id' => $player->id,
                    'club_id'   => $player->club_id,
                    'author_id' => $data['author_id'] ?? null,
                    'joined_at' => now(),
                ]);
            }
            $this->audit->log('created', 'players', 'Player created', ['player_id' => $player->id], $player);

            return $player;
        });
    }

    public function createMany(array $items): array
    {
        $created = [];
        foreach ($items as $data) {
            $created[] = $this->create($data);
        }

        return $created;
    }

    /** Profile edit. Moving a player to another club goes through transfer() so history stays right. */
    public function update(Player $player, array $data, array $files = []): Player
    {
        unset($data['club_id']);
        $data = $this->images->apply($data, $files, ['profile_image' => 'profile_url'], 'players', $player);
        $player->update($data);
        $this->audit->log('updated', 'players', 'Player updated', ['player_id' => $player->id], $player);

        return $player->fresh('club:id,name,logo_url,city');
    }

    public function transfer(Player $player, Club|string $to, User $by, ?string $note = null, ?int $jersey = null): Player
    {
        $to = $to instanceof Club ? $to : Club::findOrFail($to);

        if ($player->club_id === $to->id) {
            abort(response()->json(['success' => false, 'message' => 'The player is already at this club.', 'data' => null], 422));
        }

        return DB::transaction(function () use ($player, $to, $by, $note, $jersey) {
            $from = $player->club_id;

            PlayerHistory::where('player_id', $player->id)->whereNull('left_at')->update(['left_at' => now()]);
            PlayerHistory::create([
                'player_id' => $player->id,
                'club_id'   => $to->id,
                'author_id' => $by->id,
                'joined_at' => now(),
                'note'      => $note,
            ]);

            $player->update(['club_id' => $to->id, 'jersey_number' => $jersey]);
            $this->audit->log('transferred', 'players', "Player transferred to {$to->name}", ['player_id' => $player->id, 'from' => $from, 'to' => $to->id], $player);

            return $player->fresh('club:id,name,logo_url,city');
        });
    }

    public function history(Player $player)
    {
        return PlayerHistory::with('club:id,name,logo_url')
            ->where('player_id', $player->id)->orderByDesc('joined_at')->get()
            ->map(fn (PlayerHistory $h) => [
                'id'        => $h->id,
                'club_id'   => $h->club_id,
                'club'      => $h->club?->name ?? 'Unknown club',
                'logo_url'  => $h->club?->logo_url,
                'joined_at' => $h->joined_at,
                'left_at'   => $h->left_at,
                'note'      => $h->note,
            ]);
    }

    public function delete(Player $player): void
    {
        $id = $player->id;
        $player->delete();
        $this->audit->log('deleted', 'players', 'Player deleted', ['player_id' => $id]);
    }
}
