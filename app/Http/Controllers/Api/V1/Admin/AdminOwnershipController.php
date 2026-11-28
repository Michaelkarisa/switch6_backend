<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Helpers\Api;
use App\Http\Controllers\Controller;
use App\Models\Club;
use App\Models\League;
use App\Models\MatchModel;
use App\Services\Admin\OwnershipTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** PATCH /v1/admin/{clubs|leagues|matches}/{id}/transfer-ownership  { author_id, reason } */
class AdminOwnershipController extends Controller
{
    public function __construct(private OwnershipTransferService $ownership) {}

    public function club(Request $request, Club $club): JsonResponse        { return $this->run($request, $club); }
    public function league(Request $request, League $league): JsonResponse { return $this->run($request, $league); }
    public function match(Request $request, MatchModel $match): JsonResponse { return $this->run($request, $match->loadMissing(['homeClub', 'awayClub'])); }

    private function run(Request $request, $subject): JsonResponse
    {
        $data = $request->validate([
            'author_id' => ['required', 'uuid', 'exists:users,id'],
            'reason'    => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return Api::success(
            $this->ownership->transfer($subject, $data['author_id'], $data['reason'], $request),
            'Ownership transferred successfully',
        );
    }
}
