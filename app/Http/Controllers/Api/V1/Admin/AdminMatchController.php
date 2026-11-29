<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\MatchModel;
use App\Services\Admin\AdminMatchService;
use App\Services\ApiResponseService as Api;
use App\Services\MatchFlagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminMatchController extends Controller
{
    public function __construct(private AdminMatchService $matches) {}

    public function index(Request $request): JsonResponse
    {
        return Api::paginated($this->matches->paginate($request), 'Matches fetched successfully');
    }

    public function destroy(Request $request, MatchModel $match): JsonResponse
    {
        $id = $this->matches->softDelete($match, $request);
        return Api::success(null, "Match {$id} deleted successfully");
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $match = MatchModel::onlyTrashed()->findOrFail($id);
        return Api::success($this->matches->restore($match, $request), 'Match restored successfully');
    }

    public function forceDestroy(Request $request, MatchModel $match): JsonResponse
    {
        $id = $this->matches->forceDelete($match, $request);
        return Api::success(null, "Match {$id} permanently deleted");
    }

    public function reassign(Request $request, MatchModel $match): JsonResponse
    {
        $data = $request->validate([
            'author_id' => ['required', 'uuid', 'exists:users,id'],
        ]);

        return Api::success(
            $this->matches->reassignAuthor($match, $data['author_id'], $request),
            'Match author reassigned successfully'
        );
    }

    /** POST /v1/admin/matches/{match}/flag  { reason } — flag misconduct: the match earns its broadcaster no ad revenue. */
    public function flag(Request $request, MatchModel $match, MatchFlagService $flags): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $changed = $flags->flag($match, $request->user(), $data['reason'], $request);

        return Api::success(['flagged' => count($changed)], 'Match flagged');
    }

    /** DELETE /v1/admin/matches/{match}/flag  { note } — clear the flag (e.g. after an appeal); revenue is restored. */
    public function clearFlag(Request $request, MatchModel $match, MatchFlagService $flags): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:1000']]);
        $changed = $flags->clear($match, $request->user(), $data['note'], $request);

        return Api::success(['cleared' => count($changed)], 'Flag cleared');
    }
}
