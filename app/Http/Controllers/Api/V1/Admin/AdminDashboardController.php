<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminBidService;
use App\Services\Admin\ContentDashboardService;
use App\Services\Admin\FinanceDashboardService;
use App\Services\ApiResponseService as Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Role-specific admin dashboards: finance and content each get data tailored to their job. */
class AdminDashboardController extends Controller
{
    public function __construct(
        private FinanceDashboardService $finance,
        private ContentDashboardService $content,
        private AdminBidService $bids,
    ) {}

    /** GET /v1/admin/finance/dashboard */
    public function finance(): JsonResponse
    {
        return Api::success($this->finance->overview(), 'Finance dashboard fetched successfully');
    }

    /** GET /v1/admin/content/dashboard */
    public function content(): JsonResponse
    {
        return Api::success($this->content->overview(), 'Content dashboard fetched successfully');
    }

    /** GET /v1/admin/bids?scope=match|league&status=&q=  — every bid on the platform, with refund detail */
    public function bids(Request $request): JsonResponse
    {
        return Api::paginated($this->bids->paginate($request), 'Bids fetched successfully');
    }
}
