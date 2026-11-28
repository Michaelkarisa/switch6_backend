<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Services\ApiResponseService as Api;
use App\Services\PaymentVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin: check an M-Pesa reference against a payment with M-Pesa itself.
 *
 *   POST /v1/admin/payments/{payment}/verify                       body { reference }
 *   GET  /v1/admin/payments/{payment}/verifications/{verification} poll until status leaves 'pending'
 */
class AdminPaymentVerificationController extends Controller
{
    public function __construct(private PaymentVerificationService $verifier) {}

    public function store(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:40']]);

        if (in_array($payment->status, ['completed', 'refunded'], true)) {
            return Api::error('This payment is already ' . $payment->status . '.', 409);
        }

        $verification = $this->verifier->start($payment, $data['reference'], $request->user());

        return Api::created($this->present($verification), 'Reference checked');
    }

    public function show(Payment $payment, PaymentVerification $verification): JsonResponse
    {
        if ($verification->payment_id !== $payment->id) {
            return Api::notFound('Verification not found for this payment');
        }

        return Api::success($this->present($this->verifier->refresh($verification)), 'Verification fetched');
    }

    /** @return array<string,mixed> */
    private function present(PaymentVerification $v): array
    {
        $checks = $v->checks ?? [];

        return [
            'id'           => $v->id,
            'payment_id'   => $v->payment_id,
            'receipt'      => $v->receipt,
            'status'       => $v->status,
            'summary'      => PaymentVerificationService::summary($v->status, $checks),
            'checks'       => $checks,
            'completed_at' => $v->completed_at?->toIso8601String(),
        ];
    }
}
