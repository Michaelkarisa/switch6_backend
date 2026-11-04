<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService as Api;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Role dashboards (admin has its own under /admin/dashboard).
 */
class DashboardController extends Controller
{
    public function __construct(private DashboardService $dashboards) {}

    /** GET /v1/advertiser/dashboard */
    public function advertiser(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasAnyRole(['advertiser', 'admin', 'superadmin'])) {
            return Api::forbidden('This dashboard is for advertisers');
        }

        return Api::success($this->dashboards->advertiser($user), 'Advertiser dashboard fetched successfully');
    }

    /** GET /v1/broadcaster/dashboard */
    public function broadcaster(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasAnyRole(['broadcaster', 'admin', 'superadmin'])) {
            return Api::forbidden('This dashboard is for broadcasters');
        }

        return Api::success($this->dashboards->broadcaster($user), 'Broadcaster dashboard fetched successfully');
    }
}
