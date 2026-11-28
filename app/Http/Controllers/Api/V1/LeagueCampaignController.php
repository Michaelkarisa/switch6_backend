<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService as Api;
use App\Services\LeagueCampaignAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Analytics for league-sponsored campaigns (own campaigns for advertisers; all of them for finance admins). */
class LeagueCampaignController extends Controller
{
    public function __construct(private LeagueCampaignAnalyticsService $analytics) {}

    /** GET /v1/league-campaigns */
    public function index(Request $request): JsonResponse
    {
        $rows = $this->analytics->listFor($request->user());

        return Api::success($rows, 'League campaigns fetched successfully', ['count' => count($rows)]);
    }

    /** GET /v1/league-campaigns/{ad} */
    public function show(Request $request, string $ad): JsonResponse
    {
        $data = $this->analytics->detail($ad, $request->user());

        return $data ? Api::success($data, 'League campaign analytics fetched successfully') : Api::notFound('League campaign not found');
    }
}
