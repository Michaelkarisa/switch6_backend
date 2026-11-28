<?php

namespace App\Services;

use App\Mail\AdslotPaymentEmail;
use App\Mail\SubscriptionEmail;
use App\Models\Advertisement;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserPlanSubscription;
use App\Jobs\PaymentProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Creates payments, queues the provider (M-Pesa) request, and activates
 * whichever entity the payment is for (advertisement or subscription) once
 * the payment is confirmed. See PaymentCallbackController for the async
 * provider webhook that normally drives confirm()/fail().
 */
class PaymentService
{
    public function __construct(private AuditLogService $audit, private NotificationService $notifications) {}

    public function pay(User $user, array $data): string
    {
        try {
            $payment = Payment::create([
                'user_id'           => $user->id,
                'amount'            => $data['amount'],
                'currency'          => $data['currency'] ?? 'KES',
                'payment_method'    => $data['method'] ?? 'mpesa',
                'reference'         => null,
                'transaction_code'  => null,
                'status'            => 'pending',
                'paid_at'           => null,
                'notes'             => null,
                'phone'             => $data['details']['phone'] ?? null,
                'type'              => $data['type'],
            ]);

            PaymentProcess::dispatch($payment->id)->onQueue('payment');

            $this->audit->log('queued', 'payments', 'Payment queued for provider request', [
                'payment_id' => $payment->id,
                'type'       => $data['type'],
            ], userId: $user->id);

            return $payment->id;
        } catch (\Throwable $e) {
            Log::error("payment error: {$e}");

            return '';
        }
    }

    /** Digits only, as a Kenyan mobile number: 07xx xxx xxx, 09xx xxx xxx or 254 + 9 digits. Throws a 422 otherwise. */
    public static function cleanPhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw);

        if (! preg_match('/^(254\d{9}|0[79]\d{8})$/', $digits)) {
            throw ValidationException::withMessages([
                'phone' => ['Enter a valid Kenyan phone number (e.g. 0712 345 678 or 254712345678).'],
            ]);
        }

        return $digits;
    }

    /**
     * Send the M-Pesa prompt again for a payment that failed, or that never got an answer.
     *
     * The SAME payment is reused (so it stays linked to its ad / bids / subscription and the history is one
     * row per purchase): it goes back to 'pending', whatever it was for goes back to "awaiting payment",
     * and PaymentProcess sends a fresh STK push. A late callback for the earlier prompt is still matched
     * until the new prompt replaces the reference.
     */
    public function retry(Payment $payment, User $user, string $phone): Payment
    {
        $stop = fn (string $message, int $code = 422) =>
            abort(response()->json(['success' => false, 'message' => $message, 'data' => null], $code));

        if ($payment->user_id !== $user->id) {
            $stop('You do not own this payment', 403);
        }
        if ($payment->status === 'completed') {
            $stop('This payment has already been completed.');
        }
        if ($payment->status === 'refunded') {
            $stop('This payment was refunded. Please contact support.');
        }

        // Not failed = a prompt may still be live on the customer's phone. Don't stack a second one on top.
        if ($payment->status !== 'failed') {
            $lastActivity = $payment->transactions()->latest('created_at')->first()?->created_at ?? $payment->created_at;
            if ($lastActivity && $lastActivity->gt(now()->subSeconds((int) config('ads.payment_resend_after_seconds', 90)))) {
                $stop('An M-Pesa prompt was just sent to your phone. Give it a minute before asking for another.', 409);
            }
        }

        DB::transaction(function () use ($payment, $phone) {
            $payment->update(['status' => 'pending', 'phone' => $phone, 'notes' => null]);

            Advertisement::where('payment_id', $payment->id)->where('status', 'payment_failed')->update(['status' => 'pending']);
            UserPlanSubscription::where('payment_id', $payment->id)->where('status', 'payment_failed')->update(['status' => 'inactive']);
            $payment->matchBids()->where('status', 'payment_failed')->update(['status' => 'pending_payment']);
            $payment->leagueBids()->where('status', 'payment_failed')->update(['status' => 'pending_payment']);

            // Logged now (not just by the queued job) so a status poll straight after this call sees
            // "in flight" and not the previous attempt's 'failed'.
            Transaction::create([
                'payment_id' => $payment->id,
                'status'     => 'queued',
                'provider'   => 'mpesa',
                'metadata'   => ['message' => 'Retry requested by customer'],
            ]);
        });

        PaymentProcess::dispatch($payment->id)->onQueue('payment');

        $this->audit->log('retried', 'payments', 'Payment retried — new M-Pesa prompt queued', [
            'payment_id' => $payment->id,
        ], userId: $user->id);

        return $payment->fresh();
    }

    public function forUser(User $user)
    {
        return Payment::where('user_id', $user->id)->latest()->get();
    }

    /**
     * Confirm a payment and activate whatever it belongs to
     * (advertisement, match bid, or subscription).
     */
    public function confirm(Payment $payment, string $transactionCode): Payment
    {
        DB::transaction(function () use ($payment, $transactionCode) {
            $payment->markPaid($transactionCode);
            $this->activateRelated($payment->fresh());
        });

        $this->audit->log(
            'confirmed',
            'payments',
            'payment confirmed',
            ['transaction_code' => $transactionCode, 'payment_id' => $payment->id],
            userId: $payment->user_id,
        );

        Log::info('Payment confirmed', [
            'payment_id'       => $payment->id,
            'transaction_code' => $transactionCode,
        ]);

        // Local record first (the bell), whatever happens with external services.
        $this->notifications->notifyPayment($payment->fresh(), 'pending', 'completed');

        return $payment->fresh();
    }

    /**
     * Fail / reject a payment.
     */
    public function fail(Payment $payment, string $reason = ''): Payment
    {
        $payment->update([
            'status' => 'failed',
            'notes'  => $reason,
        ]);

        // Reflect the failure on whatever this payment was for, so it
        // doesn't sit forever as "pending_payment" / "pending".
        Advertisement::where('payment_id', $payment->id)->update(['status' => 'payment_failed']);
        UserPlanSubscription::where('payment_id', $payment->id)->update(['status' => 'payment_failed']);
        // Nothing was charged, so there is nothing to refund: the bids simply didn't go through.
        $payment->matchBids()->update(['status' => 'payment_failed']);
        $payment->leagueBids()->update(['status' => 'payment_failed']);

        $this->audit->log(
            'failed',
            'payments',
            'payment failed',
            ['payment_id' => $payment->id, 'reason' => $reason],
            userId: $payment->user_id,
        );

        $this->notifications->notifyPayment($payment->fresh(), 'pending', 'failed', $reason ?: null);

        return $payment->fresh();
    }

    /**
     * Poll the payment's latest transaction and return the up-to-date model.
     * Mirrors the required "payment polls the latest transaction status"
     * behaviour for frontend polling.
     */
    public function refreshStatus(Payment $payment): Payment
    {
        $payment->paymentStatus();

        return $payment->fresh();
    }

    /**
     * List payments related to an advertisement (its own payment plus any
     * bid payments tied to it through match_bids).
     */
    public function forAdvertisement(Advertisement $ad)
    {
        $ids = collect([$ad->payment_id])
            ->merge($ad->bids()->pluck('payment_id'))
            ->filter()
            ->unique();

        return Payment::whereIn('id', $ids)->latest()->get();
    }

    private function activateRelated(Payment $payment): void
    {
        match ($payment->type) {
            'advertisement' => $this->activateAdvertisement($payment),
            'subscription'  => $this->activateSubscription($payment),
            'match_pass'    => $this->activateMatchPass($payment),
            default => Log::warning('Payment confirmed with unknown type', ['payment_id' => $payment->id, 'type' => $payment->type]),
        };
    }

    private function activateAdvertisement(Payment $payment): void
    {
        // Direct advertisement payment (general campaign).
        $ad = Advertisement::where('payment_id', $payment->id)->first();

        if ($ad) {
            $ad->update(['status' => 'active']);
            Mail::to($ad->user->email)->queue(new AdslotPaymentEmail($ad));
        }

        // Bid campaign: one payment can cover several match_bids rows.
        $bids = $payment->matchBids()->get()->concat($payment->leagueBids()->get());

        if ($bids->isNotEmpty()) {
            $bids->each(fn ($bid) => $bid->update(['status' => 'pending']));

            $bidAd = $bids->first()->ad;
            if ($bidAd && $bidAd->status !== 'active') {
                $bidAd->update(['status' => 'active']);
                Mail::to($bidAd->user->email)->queue(new AdslotPaymentEmail($bidAd));
            }
        }
    }

    /** Payment confirmed: the match is unlocked. Safe to run twice. */
    private function activateMatchPass(Payment $payment): void
    {
        $pass = \App\Models\MatchPass::where('payment_id', $payment->id)->first();
        if (! $pass || $pass->status === 'active') {
            return;
        }
        $pass->update(['status' => 'active', 'activated_at' => now()]);
    }

    private function activateSubscription(Payment $payment): void
    {
        $sub = UserPlanSubscription::where('payment_id', $payment->id)->first();

        if (! $sub) {
            return;
        }

        DB::transaction(function () use ($sub) {
            // Only now — once payment is confirmed — do we retire the
            // user's previous active subscription.
            UserPlanSubscription::where('user_id', $sub->user_id)
                ->where('status', 'active')
                ->where('id', '!=', $sub->id)
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            $sub->update([
                'status'     => 'active',
                'starts_at'  => now(),
                'expires_at' => now()->addDays($sub->plan->duration_days),
            ]);
        });

        Mail::to($sub->user->email)->queue(new SubscriptionEmail($sub->fresh()));
    }

    /**
     * Daraja's STK callback. The only place a payment becomes 'completed'. Always safe to call twice.
     * Returns nothing: the controller always answers 200 so Daraja never retries a payload we can't resolve.
     */
    public function handleMpesaCallback(array $payload): void
    {
        $callback = data_get($payload, 'Body.stkCallback', []);
        $checkoutRequestId = $callback['CheckoutRequestID'] ?? null;

        if (! $checkoutRequestId) {
            Log::warning('mpesa callback: missing CheckoutRequestID', ['payload' => $payload]);

            return;
        }

        $payment = Payment::where('reference', $checkoutRequestId)->first();
        if (! $payment) {
            Log::warning('mpesa callback: no matching payment for reference', ['reference' => $checkoutRequestId]);

            return;
        }

        $status = ((int) ($callback['ResultCode'] ?? 1)) === 0 ? 'completed' : 'failed';

        $items = collect(data_get($callback, 'CallbackMetadata.Item', []))
            ->filter(fn ($item) => isset($item['Name']))
            ->mapWithKeys(fn ($item) => [$item['Name'] => $item['Value'] ?? null]);
        $transactionCode = $items->get('MpesaReceiptNumber');

        \App\Models\Transaction::create([
            'payment_id' => $payment->id, 'status' => $status, 'reference' => $checkoutRequestId,
            'transaction_code' => $transactionCode, 'provider' => 'mpesa', 'metadata' => $payload,
        ]);

        $payment->paymentStatus();

        $status === 'completed'
            ? $this->confirm($payment, $transactionCode ?? $checkoutRequestId)
            : $this->fail($payment, $callback['ResultDesc'] ?? 'Payment failed or was cancelled');
    }
}
