<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Services\PaymentVerificationService;
use App\Models\Advertisement;
use App\Services\Admin\AdminAdvertisementService;
use App\Services\ApiResponseService as Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAdvertisementController extends Controller
{
    public function __construct(private AdminAdvertisementService $service) {}

    public function index(Request $request): JsonResponse
    {
        return Api::paginated($this->service->paginate($request), 'Advertisements fetched successfully');
    }

    public function update(Request $request, Advertisement $advertisement): JsonResponse
    {
        $data = $request->validate([
            'title'       => ['sometimes', 'string', 'max:255'],
            'file_type'   => ['sometimes', 'in:image,video'],
            'file_path'   => ['sometimes', 'string'],
            'duration'    => ['sometimes', 'integer', 'min:1'],
            'period'      => ['nullable', 'string'],
            'end_date'    => ['nullable', 'date'],
            'target_tags' => ['nullable', 'array'],
        ]);

        return Api::success($this->service->update($advertisement, $data, $request), 'Advertisement updated');
    }

    public function setStatus(Request $request, Advertisement $advertisement): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,paused,expired']]);
        return Api::success($this->service->setStatus($advertisement, $data['status'], $request), 'Status updated');
    }

    public function destroy(Request $request, Advertisement $advertisement): JsonResponse
    {
        $this->service->delete($advertisement, $request);
        return Api::success(null, 'Advertisement deleted successfully');
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $ad = Advertisement::onlyTrashed()->findOrFail($id);
        return Api::success($this->service->restore($ad, $request), 'Advertisement restored successfully');
    }

    public function forceDestroy(Request $request, string $id): JsonResponse
    {
        $ad = Advertisement::onlyTrashed()->findOrFail($id);
        $this->service->forceDelete($ad, $request);
        return Api::success(null, 'Advertisement permanently deleted');
    }

    public function analytics(Advertisement $advertisement): JsonResponse
    {
        return Api::success($this->service->analytics($advertisement), 'Analytics fetched successfully');
    }

    public function payments(Request $request): JsonResponse
    {
        return Api::paginated($this->service->paginatePayments($request), 'Payments fetched successfully');
    }

    public function revenue(): JsonResponse
    {
        return Api::success($this->service->revenueBreakdown(), 'Revenue fetched successfully');
    }

    /** POST /v1/admin/payments/{payment}/verify  { reference } — ask M-Pesa about a customer's receipt. */
    public function verifyPayment(Request $request, Payment $payment, PaymentVerificationService $verifications): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:40']]);

        return Api::success($verifications->present($verifications->start($payment, $data['reference'], $request->user())), 'Reference check started');
    }

    /** GET /v1/admin/payments/{payment}/verifications/{verification} — poll while it is still pending. */
    public function verification(Payment $payment, string $verification, PaymentVerificationService $verifications): JsonResponse
    {
        $v = PaymentVerification::where('payment_id', $payment->id)->findOrFail($verification);

        return Api::success($verifications->present($v), 'Verification fetched successfully');
    }

    /** Confirm by hand: only a receipt that was verified first (or, if M-Pesa couldn't confirm it, one the admin acknowledged). */
    public function confirmPayment(Request $request, Payment $payment, PaymentVerificationService $verifications): JsonResponse
    {
        $data = $request->validate([
            'transaction_code'        => ['required', 'string', 'max:100'],
            'acknowledge_unconfirmed' => ['nullable', 'boolean'],
        ]);
        $verifications->assertConfirmable($payment, $data['transaction_code'], (bool) ($data['acknowledge_unconfirmed'] ?? false));

        return Api::success($this->service->confirmPayment($payment, PaymentVerificationService::normaliseReceipt($data['transaction_code']), $request), 'Payment confirmed');
    }

    public function refundPayment(Request $request, Payment $payment): JsonResponse
    {
        $r = $this->service->refundPayment($payment, $request->user());

        return Api::success($r['payment'], 'Payment refunded', ['refunded' => $r['refunded'], 'fee_kept' => $r['fee_kept']]);
    }
}
