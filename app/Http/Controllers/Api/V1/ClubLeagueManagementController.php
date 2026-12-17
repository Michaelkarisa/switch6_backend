<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Club;
use App\Models\ClubManager;
use App\Models\League;
use App\Services\ApiResponseService as Api;
use App\Services\ClubLeagueManagementService;
use App\Http\Requests\UpdateLeagueRequest;
use App\Services\ImageStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClubLeagueManagementController extends Controller
{
    public function __construct(private ClubLeagueManagementService $svc) {}

    /** GET /v1/my-clubs — clubs authored by the caller */
    public function myClubs(Request $request): JsonResponse
    {
        return Api::success($this->svc->clubsFor($request->user()), 'Clubs fetched successfully');
    }

    /** GET /v1/my-clubs/{club} — roster + performance */
    public function showClub(Request $request, Club $club): JsonResponse
    {
        // Viewing is open to every broadcaster; the response carries can_edit so the app hides what they may not do.
        // Every write route still calls assertCanEditClub, so this does not widen who can change anything.
        return Api::success($this->svc->clubOverview($club), 'Club fetched successfully');
    }

    /** PUT /v1/clubs/{club} — edit; include author_id to transfer ownership */
    public function updateClub(Request $request, Club $club): JsonResponse
    {
        $data = $request->validate([
            'name'         => ['sometimes', 'string', 'max:100'],
            'display_name' => ['sometimes', 'string', 'max:10'],
            'city'         => ['nullable', 'string', 'max:100'],
            'founded_year' => ['nullable', 'integer'],
            'stadium'      => ['nullable', 'string'],
            'jersey_color' => ['nullable', 'integer'],
            'gk_jersey_color' => ['nullable', 'integer'],
            'logo'         => ImageStorageService::RULE,
            'remove_logo'  => ['sometimes', 'boolean'],
            'author_id'    => ['sometimes', 'uuid', 'exists:users,id'],
            'edit_policy'  => ['sometimes', 'in:owner,selected,any'],
        ]);

        // Changing who may edit is an owner decision, handled separately.
        unset($data['edit_policy']);

        return Api::success($this->svc->updateClub($club, $data, $request->user(), $request->allFiles()), 'Club updated successfully');
    }

    /** PUT /v1/clubs/{club}/edit-policy — owner decides who may modify this club's data */
    public function setEditPolicy(Request $request, Club $club): JsonResponse
    {
        $data = $request->validate([
            'edit_policy'  => ['required', 'in:owner,selected,any'],
            'editor_ids'   => ['nullable', 'array', 'max:50'],
            'editor_ids.*' => ['uuid', 'exists:users,id'],
        ]);

        return Api::success(
            $this->svc->setEditPolicy($club, $data['edit_policy'], $data['editor_ids'] ?? [], $request->user()),
            'Edit permissions updated'
        );
    }

    /** POST /v1/club-managers */
    public function storeManager(Request $request): JsonResponse
    {
        $data = $request->validate([
            'club_id'     => ['required', 'exists:clubs,id'],
            'name'        => ['required', 'string', 'max:100'],
            'phone'       => ['nullable', 'string', 'max:30'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'profile_image' => ImageStorageService::RULE,
            'role'        => ['nullable', 'string', 'max:255'],
        ]);

        $manager = $this->svc->addManager($data, $request->user(), $request->allFiles());
        return Api::created($manager, 'Club manager added successfully', ['manager_id' => $manager->id]);
    }

    /** DELETE /v1/club-managers/{manager} */
    public function destroyManager(Request $request, ClubManager $manager): JsonResponse
    {
        $this->svc->removeManager($manager, $request->user());
        return Api::success(null, 'Club manager removed successfully');
    }

    /** GET /v1/my-leagues */
    public function myLeagues(Request $request): JsonResponse
    {
        return Api::success($this->svc->leaguesFor($request->user()), 'Leagues fetched successfully');
    }

    /** GET /v1/my-leagues/{league} — summary + standings + matches */
    public function showLeague(Request $request, League $league): JsonResponse
    {
        $this->svc->assertCanManage($league, $request->user());
        return Api::success($this->svc->leagueOverview($league), 'League fetched successfully');
    }

    /** PUT (or POST + _method=PUT with images) /v1/leagues/{league} — edit; include author_id to transfer ownership */
    public function updateLeague(UpdateLeagueRequest $request, League $league): JsonResponse
    {
        return Api::success(
            $this->svc->updateLeague($league, $request->validated(), $request->user(), $request->allFiles()),
            'League updated successfully'
        );
    }

    /** DELETE /v1/leagues/{league} — blocked (409) while the league has matches */
    public function destroyLeague(Request $request, League $league): JsonResponse
    {
        $this->svc->deleteLeague($league, $request->user());
        return Api::success(null, 'League deleted successfully');
    }
}
