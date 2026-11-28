<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use App\Services\PaymentVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public webhook Safaricom's Daraja API calls once the customer has
 * entered (or cancelled/failed to enter) their M-Pesa PIN. This is the
 * ONLY place a payment actually becomes "completed" — everything before
 * this is just "the STK request was accepted".
 *
 * Not behind Sanctum auth (the provider can't authenticate that way);
 * instead it's only reachable at an unguessable callback URL you set in
 * config('services.mpesa.callback_url'), same as Daraja expects.
 */
class PaymentCallbackController extends Controller
{
    public function __construct(private PaymentService $payments, private PaymentVerificationService $verifications) {}

    public function mpesa(Request $request): JsonResponse
    {
        $this->payments->handleMpesaCallback($request->all());

        // Always 200 back to Daraja: it retries on non-2xx, which would only spam us with a payload we can't resolve.
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    /** Safaricom's answer to a receipt look-up (Transaction Status). The URL carries the verification id and its signature. */
    public function verificationResult(Request $request): JsonResponse
    {
        $this->verifications->applyResult((string) $request->query('v'), (string) $request->query('s'), $request->all());

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    /** Safaricom couldn't answer the look-up in time. */
    public function verificationTimeout(Request $request): JsonResponse
    {
        $this->verifications->applyTimeout((string) $request->query('v'), (string) $request->query('s'));

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
