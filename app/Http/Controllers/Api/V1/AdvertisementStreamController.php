<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use App\Services\AdLayout;
use App\Services\AdvertisementInjectionService;
use App\Services\ApiResponseService as Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\MatchModel;
class AdvertisementStreamController extends Controller
{
    /** POST /v1/ads/inject */
    public function inject(Request $request, AdvertisementInjectionService $service): JsonResponse
    {
        $payload = $service->injectById($request->ad_id, $request->match_id, $request->stream_id);

        return Api::success($payload, 'Advertisement injected into stream successfully');
    }

    /** GET /v1/matches/{match}/ad-stream */
    public function forMatch(Request $request, MatchModel $match, AdvertisementInjectionService $service): JsonResponse
    {
        $period = $request->query('period');

        $ad = $service->selectForMatch($match->id, $period);

        if (! $ad) {
            return Api::notFound('No eligible advertisement available for this match');
        }

        // The layout tells the player whether to go full screen (video) or shrink the match to 2/3 and show the ad on the right 1/3 (image).
        return Api::success(array_merge($ad->toArray(), ['layout' => AdLayout::for($ad, $period)]), 'Advertisement ready for stream injection');
    }
}
