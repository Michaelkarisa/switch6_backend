<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\BatchStorePlayerRequest;
use App\Http\Requests\StorePlayerRequest;
use App\Http\Requests\UpdatePlayerRequest;
use App\Models\Player;
use App\Services\ApiResponseService as Api;
use App\Services\PlayerAnalyticsService;
use App\Services\PlayerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlayerController extends Controller
{
    public function __construct(private PlayerService $players, private PlayerAnalyticsService $analytics) {}

    /** POST /v1/players */
    public function store(StorePlayerRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->players->assertCanEditClub($data['club_id'], $request->user());

        $player = $this->players->create([...$data, 'author_id' => $request->user()->id], $request->allFiles());

        return Api::created($player, 'Player added successfully', ['player_id' => $player->id]);
    }

    /** POST /v1/players/batch */
    public function batchStore(BatchStorePlayerRequest $request): JsonResponse
    {
        $user = $request->user();
        foreach (array_unique(array_column($request->validated(), 'club_id')) as $clubId) {
            $this->players->assertCanEditClub($clubId, $user);
        }

        $items = array_map(fn ($i) => [...$i, 'author_id' => $user->id], $request->validated());
        $added = $this->players->createMany($items);

        return Api::batch($added, count($items), 'players');
    }

    /** GET /v1/players/{player} — profile, club, history and analytics in one response */
    public function show(Request $request, Player $player): JsonResponse
    {
        // author_id and edit_policy have to be loaded: the edit check reads them, and a club with no author_id
        // looks like nobody's, which anyone may edit. They are hidden again before the response goes out.
        $player->load('club:id,name,logo_url,city,display_name,author_id,edit_policy');
        $canEdit = $player->club ? $player->club->canBeEditedBy($request->user()) : true;
        $player->club?->makeHidden(['author_id', 'edit_policy']);

        return Api::success([
            'player'    => $player,
            'can_edit'  => $canEdit,
            'history'   => $this->players->history($player),
            'analytics' => $this->analytics->forPlayer($player),
        ], 'Player fetched successfully');
    }

    /** GET /v1/players/{player}/analytics */
    public function analytics(Player $player): JsonResponse
    {
        return Api::success($this->analytics->forPlayer($player), 'Player analytics fetched successfully');
    }

    /** PUT /v1/players/{player} */
    public function update(UpdatePlayerRequest $request, Player $player): JsonResponse
    {
        $this->players->assertCanEditClub($player->club_id, $request->user());

        return Api::success($this->players->update($player, $request->validated(), $request->allFiles()), 'Player updated successfully');
    }

    /** POST /v1/players/{player}/transfer — move to another club (found by name via GET /v1/clubs/lookup) */
    public function transfer(Request $request, Player $player): JsonResponse
    {
        $data = $request->validate([
            'club_id'       => ['required', 'uuid', 'exists:clubs,id'],
            'jersey_number' => ['nullable', 'integer', 'min:0', 'max:99'],
            'note'          => ['nullable', 'string', 'max:255'],
        ]);

        // You need edit rights on the club the player is leaving.
        $this->players->assertCanEditClub($player->club_id, $request->user());

        return Api::success(
            $this->players->transfer($player, $data['club_id'], $request->user(), $data['note'] ?? null, $data['jersey_number'] ?? null),
            'Player transferred successfully',
        );
    }

    /** DELETE /v1/players/{player} */
    public function destroy(Request $request, Player $player): JsonResponse
    {
        $this->players->assertCanEditClub($player->club_id, $request->user());
        $this->players->delete($player);

        return Api::success(null, 'Player deleted successfully');
    }
}
