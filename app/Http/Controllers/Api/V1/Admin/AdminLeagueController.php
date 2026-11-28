<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Helpers\Api;
use App\Http\Controllers\Controller;
use App\Models\League;
use App\Services\Admin\AdminLeagueService;
use App\Http\Requests\StoreLeagueRequest;
use App\Http\Requests\UpdateLeagueRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminLeagueController extends Controller
{
    public function __construct(private readonly AdminLeagueService $leagues) {}

    public function index(Request $request): JsonResponse
    {
        return Api::paginated($this->leagues->paginate($request), 'Leagues fetched successfully');
    }

    public function store(StoreLeagueRequest $request): JsonResponse
    {
        return Api::created($this->leagues->store($request->validated(), $request->allFiles(), $request->user()), 'League created successfully');
    }

    public function update(UpdateLeagueRequest $request, League $league): JsonResponse
    {
        return Api::success($this->leagues->update($league, $request->validated(), $request->allFiles(), $request), 'League updated successfully');
    }

    public function destroy(Request $request, League $league): JsonResponse
    {
        $this->leagues->delete($league, $request);
        return Api::success(null, 'League deleted successfully');
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $league = League::onlyTrashed()->findOrFail($id);
        return Api::success($this->leagues->restore($league, $request), 'League restored successfully');
    }

    public function forceDestroy(Request $request, string $id): JsonResponse
    {
        $league = League::onlyTrashed()->findOrFail($id);
        $this->leagues->forceDelete($league, $request);
        return Api::success(null, 'League permanently deleted');
    }
}
