<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdvertiserProfile;
use App\Services\ApiResponseService as Api;
use App\Services\AdvertiserProfileService;
use App\Services\LeagueBidService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** League sponsorship bids — vetted advertisers only. */
class LeagueBidController extends Controller
{
    public function __construct(private LeagueBidService $bids, private AdvertiserProfileService $profiles) {}

    /** GET /v1/league-bids/leagues?q= */
    public function leagues(Request $request): JsonResponse
    {
        $leagues = $this->bids->eligibleLeagues($request->query('q'));

        return Api::success($leagues, 'Leagues fetched successfully', ['count' => $leagues->count()]);
    }

    /** GET /v1/league-bids/status?league_id=&period= */
    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'league_id' => ['required', 'uuid', 'exists:leagues,id'],
            'period'    => ['required', 'in:before_match,first_half,halftime,second_half,fulltime'],
        ]);

        return Api::success($this->bids->auctionStatus($data['league_id'], $data['period']), 'Auction status fetched successfully');
    }

    /** POST /v1/league-bids */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'            => ['required', 'string', 'max:150'],
            'ad_format'        => ['required', 'in:image'],   // sponsor slots are images only (no video, no banners)
            'file'             => ['required_without:file_path', 'file', 'max:51200'],
            'file_path'        => ['required_without:file', 'string'],
            'width'            => ['nullable', 'integer', 'min:1', 'max:8000'],
            'height'           => ['nullable', 'integer', 'min:1', 'max:8000'],
            'banner_type'      => ['nullable', 'in:paybill,till,custom'],
            'banner_details'   => ['nullable', 'array'],
            'target_tags'      => ['nullable', 'array'],
            'currency'         => ['nullable', 'string', 'max:10'],
            'method'           => ['nullable', 'string', 'max:30'],
            'details'          => ['nullable', 'array'],
            'bids'             => ['required', 'array', 'min:1', 'max:15'],
            'bids.*.league_id' => ['required', 'uuid', 'exists:leagues,id'],
            'bids.*.period'    => ['required', 'in:before_match,first_half,halftime,second_half,fulltime'],
            'bids.*.amount'    => ['required', 'integer', 'min:1'],
        ]);

        $result = $this->bids->createBidCampaign($request->user(), $data);

        return Api::success($result, 'League bid campaign created — complete the payment prompt to submit your bids');
    }

    /** GET /v1/league-bids/my */
    public function my(Request $request): JsonResponse
    {
        $bids = $this->bids->myBids($request->user());

        return Api::success($bids, 'Your league bids fetched successfully', ['count' => $bids->count()]);
    }

    /** POST /v1/advertiser/league-sponsor/apply — ask a finance admin to approve this advertiser for leagues */
    public function apply(Request $request): JsonResponse
    {
        return Api::success($this->profiles->applyForLeagueSponsor($request->user()), 'Application received. A finance admin will review it.');
    }

    /** GET /v1/advertiser/profile */
    public function profile(Request $request): JsonResponse
    {
        $profile = $this->profiles->profileFor($request->user());

        return $profile
            ? Api::success($profile, 'Advertiser profile fetched successfully', ['categories' => AdvertiserProfile::CATEGORIES, 'blocked_reason' => $profile->blockedReason()])
            : Api::notFound('No advertiser profile on this account');
    }
}
