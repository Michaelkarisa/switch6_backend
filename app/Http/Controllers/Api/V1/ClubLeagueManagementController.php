<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Club;
use App\Models\ClubManager;
use App\Models\League;
use App\Services\ApiResponseService as Api;
use App\Services\ClubLeagueManagementService;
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
        $this->svc->assertCanManage($club, $request->user());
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
            'logo_url'     => ['nullable', 'string'],
            'author_id'    => ['sometimes', 'uuid', 'exists:users,id'],
        ]);

        return Api::success($this->svc->updateClub($club, $data, $request->user()), 'Club updated successfully');
    }

    /** POST /v1/club-managers */
    public function storeManager(Request $request): JsonResponse
    {
        $data = $request->validate([
            'club_id'     => ['required', 'exists:clubs,id'],
            'name'        => ['required', 'string', 'max:100'],
            'phone'       => ['nullable', 'string', 'max:30'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'profile_url' => ['nullable', 'string'],
            'role'        => ['nullable', 'string', 'max:255'],
        ]);

        $manager = $this->svc->addManager($data, $request->user());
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

    /** PUT /v1/leagues/{league} — edit; include author_id to transfer ownership */
    public function updateLeague(Request $request, League $league): JsonResponse
    {
        $data = $request->validate([
            'name'       => ['sometimes', 'string', 'max:100'],
            'short_name' => ['nullable', 'string', 'max:100'],
            'type'       => ['sometimes', 'string', 'max:50'],
            'logo_url'   => ['nullable', 'string'],
            'author_id'  => ['sometimes', 'uuid', 'exists:users,id'],
        ]);

        return Api::success($this->svc->updateLeague($league, $data, $request->user()), 'League updated successfully');
    }

    /** DELETE /v1/leagues/{league} — blocked (409) while the league has matches */
    public function destroyLeague(Request $request, League $league): JsonResponse
    {
        $this->svc->deleteLeague($league, $request->user());
        return Api::success(null, 'League deleted successfully');
    }
}
