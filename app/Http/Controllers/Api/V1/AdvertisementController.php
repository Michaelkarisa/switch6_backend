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

    /** POST /v1/ads */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'title'          => ['required', 'string', 'max:255'],
            'file_type'      => ['required', 'in:image,video'],
            'file'           => ['required_without:file_path', 'file', 'max:51200'], // 50MB
            'file_path'      => ['required_without:file', 'string'],
            'duration'       => ['sometimes', 'integer', 'min:1', 'max:300'],
            'period'         => ['nullable', 'string'],
            'end_date'       => ['nullable', 'date'],
            'currency'       => ['nullable', 'string', 'max:10'],
            'method'         => ['nullable', 'string', 'max:30'],
            'details'        => ['nullable', 'array'],
            'target_tags'    => ['nullable', 'array'],
            'self_advertise' => ['nullable', 'boolean'],
            // Bought by slot: which slots, and how many matches to show in.
            'periods'        => ['nullable', 'array', 'min:1', 'max:3'],
            'periods.*'      => ['string', 'in:before_match,halftime,fulltime'],
            'match_count'    => ['nullable', 'integer', 'min:1', 'max:' . (int) config('ads.general_max_matches', 50)],
        ]);

        $ad = $this->service->create($request->all(), $request->user());

        return Api::created($ad, 'Advertisement created successfully', ['advertisement_id' => $ad->id]);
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
        return Api::success($this->pricing->publicConfig(), 'Pricing fetched successfully');
    }

    /** GET /v1/ads/{advertisement} */
    public function show(Request $request, Advertisement $advertisement): JsonResponse
    {
        $user = $request->user();
        if ($advertisement->user_id !== $user->id && ! $user->hasRole('admin') && ! $user->hasRole('superadmin')) {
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
        if ($advertisement->user_id !== $user->id && ! $user->hasRole('admin') && ! $user->hasRole('superadmin')) {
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
