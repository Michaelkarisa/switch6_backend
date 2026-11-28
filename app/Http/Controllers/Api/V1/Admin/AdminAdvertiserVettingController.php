<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AdvertiserVettingService;
use App\Services\ApiResponseService as Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Finance admins vet advertisers. All logic lives in AdvertiserVettingService. */
class AdminAdvertiserVettingController extends Controller
{
    public function __construct(private AdvertiserVettingService $vetting) {}

    /** GET /v1/admin/advertisers?filter=&q=&category=&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        return Api::paginated($this->vetting->paginate($request), 'Advertisers fetched successfully', ['counts' => $this->vetting->counts()]);
    }

    /** GET /v1/admin/advertisers/{user}: full record for the review page (details, licence, track record). */
    public function show(User $user): JsonResponse
    {
        return Api::success($this->vetting->detail($user), 'Advertiser fetched successfully');
    }

    public function approve(Request $request, User $user): JsonResponse
    {
        return Api::success($this->vetting->approve($user, $request->user()), 'Advertiser approved');
    }

    public function reject(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        return Api::success($this->vetting->reject($user, $request->user(), $data['reason']), 'Advertiser rejected');
    }

    public function violation(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $r = $this->vetting->reportViolation($user, $request->user(), $data['reason']);

        return Api::success($r['profile'], 'Ads stopped and account suspended. No refund is due.', ['ads_stopped' => $r['ads_stopped']]);
    }

    public function verifyLicense(Request $request, User $user): JsonResponse
    {
        return Api::success($this->vetting->verifyLicense($user, $request->user()), 'Licence verified');
    }

    public function approveLeague(Request $request, User $user): JsonResponse
    {
        return Api::success($this->vetting->approveLeagueSponsor($user, $request->user()), 'Advertiser approved for league sponsorship');
    }

    public function revokeLeague(Request $request, User $user): JsonResponse
    {
        return Api::success($this->vetting->revokeLeagueSponsor($user, $request->user()), 'League sponsorship approval revoked');
    }
}
