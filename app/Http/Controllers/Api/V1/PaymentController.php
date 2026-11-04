<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use App\Models\Payment;
use App\Services\ApiResponseService as Api;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    /** POST /v1/payments/{payment}/retry — send the M-Pesa prompt again for a failed / unanswered payment */
    public function retry(Request $request, Payment $payment): JsonResponse
    {
        $data  = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $phone = PaymentService::cleanPhone($data['phone']);

        return Api::success(
            $this->payments->retry($payment, $request->user(), $phone),
            'M-Pesa prompt sent',
            ['payment_id' => $payment->id],
        );
    }

    /**
     * POST /v1/payments/{payment}/fail — the customer cancels a payment that hasn't completed.
     * (There is deliberately no customer-facing "confirm": references are verified by an admin.)
     */
    public function fail(Request $request, Payment $payment): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($request, $payment->user_id, 'payment')) {
            return $denied;
        }
        if (in_array($payment->status, ['completed', 'refunded'], true)) {
            return Api::error('This payment is already ' . $payment->status . ' and cannot be cancelled.', 422);
        }

        $payment = $this->payments->fail($payment, $request->input('reason', ''));

        return Api::success($payment, 'Payment marked as failed');
    }

    /** GET /v1/payments/{payment}/status — polls the latest transaction status */
    public function status(Request $request, Payment $payment): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($request, $payment->user_id, 'payment')) {
            return $denied;
        }

        $payment = $this->payments->refreshStatus($payment);

        return Api::success($payment, 'Payment status fetched successfully');
    }

    /** GET /v1/ads/{advertisement}/payments */
    public function index(Request $request, Advertisement $advertisement): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($request, $advertisement->user_id, 'advertisement')) {
            return $denied;
        }

        $payments = $this->payments->forAdvertisement($advertisement);

        return Api::success($payments, 'Payments fetched successfully', [
            'count' => $payments->count(),
        ]);
    }

    /** GET /v1/payments/my */
    public function myPayments(Request $request): JsonResponse
    {
        $payments = $this->payments->forUser($request->user());

        return Api::success($payments, 'Your payments fetched successfully', [
            'count' => $payments->count(),
        ]);
    }

    /** Owners and admins only. */
    private function denyUnlessOwner(Request $request, ?string $ownerId, string $what): ?JsonResponse
    {
        $user = $request->user();

        if ($ownerId === $user->id || $user->hasRole('admin') || $user->hasRole('superadmin')) {
            return null;
        }

        return Api::forbidden("You do not own this {$what}");
    }
}
