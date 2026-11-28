<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminSystemService;
use App\Services\ApiResponseService as Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminSystemController extends Controller
{
    public function __construct(private AdminSystemService $system) {}

    public function health(): JsonResponse
    {
        return Api::success($this->system->health(), 'System health fetched successfully');
    }

    public function clearCache(Request $request): JsonResponse
    {
        $this->system->clearCache($request);

        return Api::success(null, 'Cache cleared successfully');
    }

    public function clearCacheKey(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:255']]);
        $this->system->clearCacheKey($data['key']);

        return Api::success(null, "Cache key '{$data['key']}' cleared");
    }

    public function failedJobs(Request $request): JsonResponse
    {
        return Api::paginated($this->system->failedJobs((int) $request->query('per_page', 20)), 'Failed jobs fetched successfully');
    }

    public function retryJob(Request $request, int $id): JsonResponse
    {
        return $this->system->retryJob($id, $request)
            ? Api::success(null, "Job #{$id} queued for retry")
            : Api::notFound("Failed job #{$id} not found");
    }

    public function deleteJob(Request $request, int $id): JsonResponse
    {
        $this->system->deleteJob($id, $request);

        return Api::success(null, "Job #{$id} deleted");
    }

    public function flushFailedJobs(Request $request): JsonResponse
    {
        return Api::success(null, "{$this->system->flushFailedJobs($request)} failed jobs flushed");
    }
}
