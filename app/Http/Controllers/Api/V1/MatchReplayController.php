<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MatchModel;
use App\Services\ApiResponseService as Api;
use App\Services\MatchReplayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MatchReplayController extends Controller
{
    public function __construct(private MatchReplayService $replays) {}

    /** GET /v1/matches/{match}/replay — the owner (or an admin) rewatches a completed match and sees its events. */
    public function show(Request $request, string $id): JsonResponse
    {
        $match = MatchModel::where('id', $id)->orWhere('slug', $id)->first();   // the app links by slug
        if (! $match) {
            return Api::notFound('Match not found');
        }
        if (! $this->replays->canView($request->user(), $match)) {
            return Api::error('You can only view replays of your own matches.', 403);
        }

        return Api::success($this->replays->detail($match), 'Replay fetched successfully');
    }

    /**
     * POST /v1/stream-replay — the media server posts the HLS URL once a match is completed.
     * Guarded by a shared secret (X-Media-Key), so nobody else can attach a link to a match.
     */
    public function store(Request $request): JsonResponse
    {
        $key = (string) config('services.media_server.key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Media-Key'))) {
            return Api::error('Unauthorized', 401);
        }

        $data = $request->validate(['match_id' => ['required', 'uuid', 'exists:matches,id'], 'replay_url' => ['required', 'url', 'max:1000']]);
        $this->replays->attach(MatchModel::findOrFail($data['match_id']), $data['replay_url']);

        return Api::success(['match_id' => $data['match_id']], 'Replay attached');
    }
}
