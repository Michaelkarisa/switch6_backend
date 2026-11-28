<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Checks a customer's M-Pesa receipt before an admin confirms a payment by hand.
 *
 *   • Local checks run at once: the payment is still open and the receipt isn't already used on another payment.
 *   • Safaricom's Transaction Status API is then asked about the receipt. It answers a few seconds later by calling us
 *     back, so the verification stays `pending` until then. Our answer-matching is: the callback URL carries the
 *     verification id and a signature, so a made-up callback can't complete anything.
 *   • Result: verified (everything matches) · rejected (something is wrong) · unconfirmed (nothing wrong, but M-Pesa
 *     couldn't confirm: the admin must check the statement and say so).
 *
 * confirm is only allowed after a verification of the SAME receipt (assertConfirmable).
 */
class PaymentVerificationService
{
    public function __construct(private MpesaService $mpesa, private AuditLogService $audit) {}

    public static function normaliseReceipt(string $receipt): string
    {
        return strtoupper(preg_replace('/\s+/', '', $receipt));
    }

    /** Start (or reuse) a verification of `$receipt` for `$payment`. */
    public function start(Payment $payment, string $receipt, User $admin): PaymentVerification
    {
        $receipt = self::normaliseReceipt($receipt);
        if (! preg_match('/^[A-Z0-9]{8,12}$/', $receipt)) {
            throw ValidationException::withMessages(['reference' => ['An M-Pesa reference is 10 letters and numbers, like SGL7X2K9QP.']]);
        }
        if (in_array($payment->status, ['completed', 'refunded'], true)) {
            throw ValidationException::withMessages(['payment' => ['This payment is already ' . $payment->status . '.']]);
        }

        // Asking again for the same receipt while an answer is still coming just returns that verification.
        $open = PaymentVerification::where('payment_id', $payment->id)->where('receipt', $receipt)->where('status', 'pending')
            ->where('created_at', '>', now()->subMinutes(5))->latest()->first();
        if ($open) {
            return $open;
        }

        $checks = $this->localChecks($payment, $receipt);
        $v = PaymentVerification::create([
            'payment_id' => $payment->id, 'requested_by' => $admin->id, 'receipt' => $receipt, 'status' => 'pending', 'checks' => $checks,
        ]);

        if (! $this->mpesa->canVerifyReceipts()) {
            $v->forceFill(['checks' => array_merge($checks, [[
                'key' => 'mpesa_lookup', 'label' => 'Look up the receipt at M-Pesa', 'status' => 'skip',
                'detail' => 'The M-Pesa receipt look-up isn’t set up on this server, so the receipt can’t be checked automatically.',
            ]])]);
            return $this->finish($v, $payment);
        }

        $sig = hash_hmac('sha256', $v->id, (string) config('app.key'));
        $q   = '?' . http_build_query(['v' => $v->id, 's' => $sig]);
        $res = $this->mpesa->queryReceipt($receipt, config('services.mpesa.verification_result_url') . $q, config('services.mpesa.verification_timeout_url') . $q);

        if (! $res['ok']) {
            $v->forceFill(['checks' => array_merge($checks, [[
                'key' => 'mpesa_lookup', 'label' => 'Look up the receipt at M-Pesa', 'status' => 'warn',
                'detail' => 'M-Pesa could not be reached just now. Try again, or check the receipt in the M-Pesa statement.',
            ]])]);
            return $this->finish($v, $payment);
        }

        $v->forceFill(['conversation_id' => $res['conversation_id'], 'checks' => array_merge($checks, [[
            'key' => 'mpesa_lookup', 'label' => 'Look up the receipt at M-Pesa', 'status' => 'pending', 'detail' => 'Waiting for Safaricom to answer…',
        ]])])->save();

        return $v->fresh();
    }

    /** Safaricom's answer arrives (callback). Only a signed URL for a still-pending verification is accepted. */
    public function applyResult(string $verificationId, string $signature, array $payload): void
    {
        if (! hash_equals(hash_hmac('sha256', $verificationId, (string) config('app.key')), $signature)) {
            return;
        }
        $v = PaymentVerification::find($verificationId);
        if (! $v || $v->status !== 'pending') {
            return;
        }
        $payment = $v->payment;
        $result  = $payload['Result'] ?? [];
        $code    = (int) ($result['ResultCode'] ?? -1);

        $checks = array_values(array_filter($v->checks ?? [], fn ($c) => $c['key'] !== 'mpesa_lookup'));

        if ($code !== 0) {
            $checks[] = ['key' => 'mpesa_lookup', 'label' => 'Receipt exists at M-Pesa', 'status' => 'fail',
                'detail' => (string) ($result['ResultDesc'] ?? 'M-Pesa has no record of this receipt.')];
            $v->forceFill(['checks' => $checks]);
            $this->finish($v, $payment);
            return;
        }

        $p = $this->parameters($result);
        $checks[] = ['key' => 'mpesa_lookup', 'label' => 'Receipt exists at M-Pesa', 'status' => 'pass', 'detail' => 'M-Pesa found receipt ' . $v->receipt . '.'];

        $status = strtolower((string) ($p['TransactionStatus'] ?? ''));
        $checks[] = $status === ''
            ? ['key' => 'completed', 'label' => 'Transaction completed', 'status' => 'warn', 'detail' => 'M-Pesa did not say whether it completed.']
            : ['key' => 'completed', 'label' => 'Transaction completed', 'status' => $status === 'completed' ? 'pass' : 'fail', 'detail' => 'M-Pesa status: ' . ($p['TransactionStatus'] ?? '')];

        if (isset($p['Amount'])) {
            $paid = (float) $p['Amount'];
            $checks[] = ['key' => 'amount', 'label' => 'Amount matches', 'status' => abs($paid - (float) $payment->amount) < 0.01 ? 'pass' : 'fail',
                'detail' => 'Received KES ' . number_format($paid, 2) . '; this payment is KES ' . number_format($payment->amount, 2) . '.'];
        } else {
            $checks[] = ['key' => 'amount', 'label' => 'Amount matches', 'status' => 'warn', 'detail' => 'M-Pesa did not return the amount.'];
        }

        $shortcode = (string) config('services.mpesa.shortcode');
        $to = (string) ($p['CreditPartyName'] ?? '');
        $checks[] = $to === '' || $shortcode === ''
            ? ['key' => 'paid_to', 'label' => 'Paid to us', 'status' => 'warn', 'detail' => 'M-Pesa did not say who received it.']
            : ['key' => 'paid_to', 'label' => 'Paid to us', 'status' => str_contains($to, $shortcode) ? 'pass' : 'fail', 'detail' => 'Received by: ' . $to];

        $from  = (string) ($p['DebitPartyName'] ?? '');
        $phone = $this->digits($payment->phone);
        $checks[] = $from === '' || $phone === ''
            ? ['key' => 'paid_from', 'label' => 'Paid from the customer’s phone', 'status' => 'warn', 'detail' => 'Could not compare the sender’s phone number.']
            : ['key' => 'paid_from', 'label' => 'Paid from the customer’s phone', 'status' => str_contains($this->digits($from), substr($phone, -9)) ? 'pass' : 'warn',
                'detail' => str_contains($this->digits($from), substr($phone, -9)) ? 'Sent from ' . $from . '.' : 'Sent from ' . $from . ', not the phone on this payment. They may have paid from another phone.'];

        $v->forceFill(['checks' => $checks]);
        $this->finish($v, $payment);
    }

    /** Safaricom couldn't answer in time. */
    public function applyTimeout(string $verificationId, string $signature): void
    {
        if (! hash_equals(hash_hmac('sha256', $verificationId, (string) config('app.key')), $signature)) {
            return;
        }
        $v = PaymentVerification::find($verificationId);
        if (! $v || $v->status !== 'pending') {
            return;
        }
        $checks = array_values(array_filter($v->checks ?? [], fn ($c) => $c['key'] !== 'mpesa_lookup'));
        $checks[] = ['key' => 'mpesa_lookup', 'label' => 'Look up the receipt at M-Pesa', 'status' => 'warn',
            'detail' => 'M-Pesa did not answer in time. Try again, or check the receipt in the M-Pesa statement.'];
        $v->forceFill(['checks' => $checks]);
        $this->finish($v, $v->payment);
    }

    /** An admin may confirm only a receipt that was verified; "unconfirmed" needs them to say they checked the statement. */
    public function assertConfirmable(Payment $payment, string $receipt, bool $acknowledgedUnconfirmed): void
    {
        $receipt = self::normaliseReceipt($receipt);
        $v = PaymentVerification::where('payment_id', $payment->id)->where('receipt', $receipt)->where('status', '!=', 'pending')->latest()->first();

        if (! $v) {
            throw ValidationException::withMessages(['transaction_code' => ['Check this reference with M-Pesa first.']]);
        }
        if ($v->status === 'rejected') {
            throw ValidationException::withMessages(['transaction_code' => ['This reference failed verification and can’t be confirmed.']]);
        }
        if ($v->status === 'unconfirmed' && ! $acknowledgedUnconfirmed) {
            throw ValidationException::withMessages(['acknowledge_unconfirmed' => ['M-Pesa could not fully confirm this. Check the statement and tick the box to confirm.']]);
        }
    }

    public function present(PaymentVerification $v): array
    {
        return [
            'id' => $v->id, 'payment_id' => $v->payment_id, 'receipt' => $v->receipt, 'status' => $v->status,
            'summary' => (string) $v->summary, 'checks' => $v->checks ?? [], 'completed_at' => optional($v->completed_at)->toIso8601String(),
        ];
    }

    /* ── internals ───────────────────────────────────────────────── */

    /** @return list<array{key:string,label:string,status:string,detail:string}> */
    private function localChecks(Payment $payment, string $receipt): array
    {
        $used = Payment::where('transaction_code', $receipt)->where('id', '!=', $payment->id)->exists();

        return [
            ['key' => 'unused', 'label' => 'Reference not used before', 'status' => $used ? 'fail' : 'pass',
                'detail' => $used ? 'This reference is already recorded against another payment.' : 'No other payment uses this reference.'],
        ];
    }

    /** Work out the overall status from the checks and save. */
    private function finish(PaymentVerification $v, Payment $payment): PaymentVerification
    {
        $statuses = array_column($v->checks ?? [], 'status');
        [$status, $summary] = match (true) {
            in_array('fail', $statuses, true)    => ['rejected', 'Something doesn’t match, so this reference can’t be confirmed.'],
            in_array('pending', $statuses, true) => ['pending', 'Waiting for M-Pesa…'],
            array_diff($statuses, ['pass']) === [] => ['verified', 'M-Pesa confirms this payment. You can confirm it now.'],
            default                              => ['unconfirmed', 'Nothing is wrong, but M-Pesa couldn’t fully confirm it. Check the M-Pesa statement before confirming.'],
        };
        $v->forceFill(['status' => $status, 'summary' => $summary, 'completed_at' => $status === 'pending' ? null : now()])->save();

        $this->audit->log('admin_payment_verified', 'payments', "Payment reference checked: {$status}",
            ['payment_id' => $payment->id, 'receipt' => $v->receipt, 'status' => $status], $payment, userId: $v->requested_by);

        return $v->fresh();
    }

    /** M-Pesa returns [{Key, Value}, …]; turn it into [Key => Value]. */
    private function parameters(array $result): array
    {
        $out = [];
        foreach (($result['ResultParameters']['ResultParameter'] ?? []) as $row) {
            if (isset($row['Key'])) {
                $out[$row['Key']] = $row['Value'] ?? null;
            }
        }

        return $out;
    }

    private function digits(?string $s): string
    {
        return preg_replace('/\D/', '', (string) $s);
    }
}
