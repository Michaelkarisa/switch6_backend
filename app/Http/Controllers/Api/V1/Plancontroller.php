<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\UserPlanSubscription;
use App\Services\ApiResponseService as Api;
use App\Services\PlanSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlanController extends Controller
{
    public function __construct(private PlanSubscriptionService $subscriptions) {}

    /** GET /v1/plans */
    public function index(): JsonResponse
    {
        return Api::success($this->subscriptions->activePlans(), 'Plans fetched successfully');
    }

    /** GET /v1/plans/{plan} */
    public function show(Plan $plan): JsonResponse
    {
        return Api::success($plan, 'Plan fetched successfully');
    }

    /** GET /v1/billing/options — which ways of paying this broadcaster can use (an admin pilot may switch one off). */
    public function billingOptions(Request $request, \App\Services\FeatureRestrictionService $restrictions): JsonResponse
    {
        return Api::success($restrictions->billingOptions($request->user()), 'Billing options fetched successfully');
    }

    /** POST /v1/match-passes  { match_id, plan_id, quality, method, details } — pay for one match */
    public function buyMatchPass(Request $request): JsonResponse
    {
        $data = $request->validate([
            'match_id' => ['required', 'uuid', 'exists:matches,id'],
            'plan_id'  => ['required', 'uuid', 'exists:plans,id'],
            'quality'  => ['nullable', 'integer', 'in:480,720,1080,1440,2160'],
            'method'   => ['nullable', 'string', 'max:30'],
            'details'  => ['nullable', 'array'],
        ]);

        $result = $this->subscriptions->buyMatchPass($request->user(), $data);

        return Api::created($result['data'], $result['message']);
    }

    /** GET /v1/match-passes — my passes */
    public function matchPasses(Request $request): JsonResponse
    {
        return Api::success($this->subscriptions->passes($request->user()), 'Match passes fetched successfully');
    }

    /** POST /v1/plans/{plan}/subscribe */
    public function subscribe(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'quality'  => ['nullable', 'integer', 'in:480,720,1080,2160'],
            'method'   => ['nullable', 'string', 'max:30'],
            'currency' => ['nullable', 'string', 'max:10'],
            'details'  => ['nullable', 'array'],
        ]);

        $data['plan_id'] = $plan->id;

        $result = $this->subscriptions->subscribe($request->user(), $data);

        return Api::created($result['data'], $result['message']);
    }

   
    /** DELETE /v1/subscriptions/{subscription} */
    public function cancel(Request $request, UserPlanSubscription $subscription): JsonResponse
    {
        if ($subscription->user_id !== $request->user()->id) {
            return Api::forbidden('You do not own this subscription');
        }

        $sub = $this->subscriptions->cancel($subscription);

        return Api::success($sub, 'Subscription cancelled successfully');
    }

    /** GET /v1/subscriptions/current */
    public function current(Request $request): JsonResponse
    {
        $sub = $this->subscriptions->current($request->user());

        return Api::success($sub, 'Current subscription fetched successfully');
    }

    /** GET /v1/subscriptions/history */
    public function history(Request $request): JsonResponse
    {
        $history = $this->subscriptions->history($request->user());

        return Api::success($history, 'Subscription history fetched successfully', [
           // 'count' => $history->a,
        ]);
    }
}
