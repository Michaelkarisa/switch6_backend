<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\League;
use App\Services\ApiResponseService as Api;
use App\Services\LeagueFixtureService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeagueFixtureController extends Controller
{
    public function __construct(private LeagueFixtureService $fixtures) {}

    /**
     * GET /v1/leagues/{league}/fixtures?match_date=2026-12-05T15:00&home_club_id=&away_club_id=
     * The "create match" form calls this after the broadcaster picks a league and a date/time, so they can
     * reference the league's official match. Optional: an empty list just means create the match as usual.
     */
    public function index(Request $request, string $league): JsonResponse
    {
        $data = $request->validate([
            'match_date'   => ['required', 'date'],
            'home_club_id' => ['nullable', 'uuid'],
            'away_club_id' => ['nullable', 'uuid'],
        ]);

        $model = League::where('id', $league)->first();
        if (! $model) {
            return Api::error('League not found', 404);
        }

        return Api::success(
            $this->fixtures->lookup($model, Carbon::parse($data['match_date']), $data['home_club_id'] ?? null, $data['away_club_id'] ?? null, $request->user()?->id)->values(),
            'League matches fetched successfully',
        );
    }
}
