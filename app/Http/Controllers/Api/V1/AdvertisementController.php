<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use App\Services\AdPricingService;
use App\Services\AdvertisementService;
use App\Services\ApiResponseService as Api;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdvertisementController extends Controller
{
    public function __construct(private AdvertisementService $service, private AdPricingService $pricing) {}

    /** GET /v1/ads */
    public function index(Request $request): JsonResponse
    {
        return Api::success(
            $this->service->listForUser($request->user()),
            'Advertisements fetched successfully'
        );
    }

    /** Rules shared by advertiser and self ads. */
    private function creativeRules(bool $allowBanner = false): array
    {
        return [
            'title'          => ['required', 'string', 'max:255'],
            'ad_format'      => ['required_without:file_type', $allowBanner ? 'in:video,image,banner' : 'in:video,image'],
            'file_type'      => ['required_without:ad_format', 'in:image,video'], // legacy clients
            'file'           => ['required_without:file_path', 'file', 'max:51200'], // 50MB
            'file_path'      => ['required_without:file', 'string'],
            'width'          => ['nullable', 'integer', 'min:1', 'max:8000'],        // reported for videos
            'height'         => ['nullable', 'integer', 'min:1', 'max:8000'],
            'duration'       => ['sometimes', 'integer', 'min:1', 'max:300'],
            'end_date'       => ['nullable', 'date'],
            'periods'        => ['nullable', 'array', 'min:1', 'max:3'],
            'periods.*'      => ['string', 'in:before_match,first_half,halftime,second_half,fulltime'],
            // video: before_match, halftime, fulltime only; images may also use first_half / second_half (checked in the service)
            'banner_type'    => ['nullable', 'in:paybill,till,donation,custom'],
            'banner_details' => ['nullable', 'array'],
            'banner_details.paybill' => ['nullable', 'string', 'max:12'],
            'banner_details.account' => ['nullable', 'string', 'max:60'],
            'banner_details.till'    => ['nullable', 'string', 'max:12'],
            'banner_details.message' => ['nullable', 'string', 'max:160'],
        ];
    }

    /** POST /v1/ads — advertisers: buy slots across matches (video or image; no banners) */
    public function store(Request $request): JsonResponse
    {
        $request->validate($this->creativeRules() + [
            'period'           => ['nullable', 'string'],
            'currency'         => ['nullable', 'string', 'max:10'],
            'method'           => ['nullable', 'string', 'max:30'],
            'details'          => ['nullable', 'array'],
            'target_tags'      => ['nullable', 'array'],
            'content_category' => ['nullable', 'string', 'max:40'],
            'match_count'      => ['nullable', 'integer', 'min:1', 'max:' . (int) config('ads.general_max_matches', 50)],
        ]);

        $ad = $this->service->create($request->all(), $request->user());

        return Api::created($ad, 'Advertisement created successfully', ['advertisement_id' => $ad->id]);
    }

    /** POST /v1/ads/self — broadcasters: promote on their OWN matches (Pro; donation banners on Standard) */
    public function storeSelf(Request $request): JsonResponse
    {
        $request->validate($this->creativeRules(true) + [
            'periods' => ['required', 'array', 'min:1', 'max:3'],
            'phone'   => ['nullable', 'string', 'max:20'], // needed only when the ad is over the free monthly allowance
        ]);

        $result = $this->service->createSelfAd($request->all(), $request->user());

        return Api::created(
            $result['advertisement'],
            $result['billed'] ? 'Ad created — complete the M-Pesa prompt to activate it' : 'Ad created and live on your matches',
            ['advertisement_id' => $result['advertisement']->id, 'billed' => $result['billed'], 'price' => $result['price'], 'usage' => $result['usage']],
        );
    }

    /**
     * POST /v1/ads/banner — M-Pesa payment-details card (till / paybill / send money), 4:3 PNG drawn by the web app.
     * Allowed on every plan: it is how a club collects donations, so it is free and not counted
     * towards the monthly self-ad allowance.
     */
    public function storeBanner(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'        => ['required', 'string', 'max:150'],
            'kind'         => ['required', 'in:till,paybill,send_money'],
            'number'       => ['required', 'string', 'max:20'],
            'account'      => ['nullable', 'string', 'max:20', 'required_if:kind,paybill'],
            'account_name' => ['required', 'string', 'max:60'],
            'tagline'      => ['nullable', 'string', 'max:120'],
            'file'         => ['required', 'file', 'max:10240'],
            'width'        => ['nullable', 'integer'],
            'height'       => ['nullable', 'integer'],
        ]);

        $ad = $this->service->createDonationBanner([...$data, 'file' => $request->file('file')], $request->user());

        return Api::created($ad, 'Banner created and live on your matches', ['advertisement_id' => $ad->id]);
    }

    /** GET /v1/ads/self/usage — free ads left this month, price per extra ad, whether the plan allows self ads */
    public function selfUsage(Request $request): JsonResponse
    {
        return Api::success($this->service->selfAdUsage($request->user()), 'Self-ad usage fetched successfully');
    }

    /**
     * POST /v1/ads/{advertisement}/payments
     * Pay for an unpaid ad (or retry its failed / unanswered payment) and send the M-Pesa prompt.
     * Returns the payment (status 'pending'); the UI then polls GET /v1/payments/{id}/status.
     */
    public function pay(Request $request, Advertisement $advertisement): JsonResponse
    {
        $data  = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $phone = PaymentService::cleanPhone($data['phone']);

        $payment = $this->service->startPayment($advertisement, $request->user(), $phone);

        return Api::created($payment, 'M-Pesa prompt sent', ['payment_id' => $payment->id]);
    }

    /** GET /v1/ads/pricing — slot prices so the UI can show the exact amount up front */
    public function pricing(): JsonResponse
    {
        return Api::success(
            $this->pricing->publicConfig() + ['formats' => app(\App\Services\AdFormatService::class)->publicSpecs()],
            'Pricing fetched successfully'
        );
    }

    /** GET /v1/ads/{advertisement} */
    public function show(Request $request, Advertisement $advertisement): JsonResponse
    {
        $user = $request->user();
        if ($advertisement->user_id !== $user->id && ! $user->isAnyAdmin()) {
            return Api::forbidden('You do not own this advertisement');
        }

        return Api::success($advertisement, 'Advertisement fetched successfully');
    }

    /** PATCH /v1/ads/{advertisement}/status — owner pauses / resumes */
    public function updateStatus(Request $request, Advertisement $advertisement): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,paused']]);

        return Api::success(
            $this->service->setOwnerStatus($advertisement, $data['status'], $request->user()),
            'Advertisement status updated'
        );
    }

    /** DELETE /v1/ads/{advertisement} */
    public function destroy(Request $request, Advertisement $advertisement): JsonResponse
    {
        // Owners and admins may delete
        $user = $request->user();
        if ($advertisement->user_id !== $user->id && ! $user->isAnyAdmin()) {
            return Api::forbidden('You do not own this advertisement');
        }

        $this->service->delete($advertisement, $user);

        return Api::success(null, 'Advertisement deleted successfully');
    }

    /** GET /v1/ads/select */
    public function select(Request $request): JsonResponse
    {
        $ad = $this->service->selectForMatch(
            $request->query('match_id'),
            $request->query('period'),
        );

        if (! $ad) {
            return Api::notFound('No eligible advertisement found');
        }

        return Api::success($ad, 'Advertisement selected for stream injection');
    }
}
