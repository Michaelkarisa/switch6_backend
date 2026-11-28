<?php

namespace App\Services;

use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refunds.
 *
 *  • A BID pays a separate processing fee (ads.bid_fee_percent, default 5%) ON TOP of the bid amount, shown before
 *    the advertiser pays and stored on the bid (fee_amount). A bid that doesn't win gets its FULL bid amount back;
 *    the processing fee is not refundable. Bids paid before this policy have no stored fee and keep the old rule
 *    (95% back, 5% kept), so nobody's terms change after the fact.
 *  • An advertiser suspended for a policy violation gets NO refund of any kind.
 *  • Non-bid ad payments (a general campaign) are refunded in full by an admin, unless the advertiser violated policy.
 *
 * Every refund is written to the ledger as a 'refund' transaction and the customer is notified locally.
 * (Money movement itself, the M-Pesa reversal, happens outside the app: finance pays out the figure recorded here.)
 */
class BidRefundService
{
    public function __construct(private AuditLogService $audit, private NotificationService $notifications) {}

    public function feePercent(): float
    {
        return (float) config('ads.bid_fee_percent', 5);
    }

    /** The processing fee charged on top of a bid amount (rounded up to a whole shilling). */
    public function feeFor(int $amount): int
    {
        return $amount > 0 ? (int) ceil($amount * $this->feePercent() / 100) : 0;
    }

    /** @return array{fee:int, refundable:int} — legacy rule for bids paid before the separate processing fee: the cost is rounded up, so the customer never gets more than 95%. */
    public function split(int $amount): array
    {
        $fee = (int) ceil($amount * $this->feePercent() / 100);

        return ['fee' => $fee, 'refundable' => max(0, $amount - $fee)];
    }

    /** True when the advertiser's account was suspended for a violation (no refunds then). */
    public function refundBlocked(?string $userId): bool
    {
        if (! $userId) {
            return false;
        }

        $profile = User::find($userId)?->advertiserProfile;

        return $profile && $profile->vetting_status === 'suspended';
    }

    /** Refund one lost (or admin-selected) bid: 95% back, 5% kept. Idempotent: a refunded bid is skipped. */
    public function refundBid(MatchBid|LeagueBid $bid, string $reason = 'Bid did not win a slot'): int
    {
        if ($bid->refunded_at || $this->refundBlocked($bid->user_id)) {
            return 0;
        }

        // Fee stored at payment time = new policy: the full bid amount goes back, the processing fee stays.
        $feeCharged = (int) $bid->fee_amount > 0;
        $split = $feeCharged
            ? ['fee' => (int) $bid->fee_amount, 'refundable' => (int) $bid->amount]
            : $this->split((int) $bid->amount);

        DB::transaction(function () use ($bid, $split, $reason) {
            $bid->update(['fee_amount' => $split['fee'], 'refund_amount' => $split['refundable'], 'refunded_at' => now()]);
            $this->ledger($bid->payment_id, $split['refundable'], $reason, ['bid_id' => $bid->id, 'fee_kept' => $split['fee'], 'bid_amount' => (int) $bid->amount]);
        });

        if ($bid->user_id && ($user = User::find($bid->user_id))) {
            $this->notifications->notifyUser($user, [
                'type' => 'bid.refunded', 'kind' => 'info', 'title' => 'Bid refunded',
                'message' => $feeCharged
                    ? 'Your full bid of KES ' . number_format($split['refundable']) . ' was refunded. The KES ' . number_format($split['fee']) . ' processing fee is not refundable.'
                    : 'KES ' . number_format($split['refundable']) . ' was refunded. KES ' . number_format($split['fee']) . ' (5%) is the non-refundable bid cost.',
            ]);
        }

        $this->audit->log('bid_refunded', 'payments', 'Bid refunded', ['bid_id' => $bid->id, 'refund' => $split['refundable'], 'fee' => $split['fee']], $bid);

        return $split['refundable'];
    }

    /**
     * Admin refund of a whole payment. Each bid comes back at its full bid amount (the processing fee is kept; older bids keep the 95% rule); anything else comes back in full.
     * Blocked entirely for advertisers suspended for a violation.
     *
     * @return array{refunded:int, fee_kept:int}
     */
    public function refundPayment(Payment $payment, User $admin): array
    {
        if ($this->refundBlocked($payment->user_id)) {
            throw ValidationException::withMessages(['payment' => ['This advertiser was suspended for a policy violation. No refund is due.']]);
        }
        if ($payment->status !== 'completed' && $payment->status !== 'refunded') {
            throw ValidationException::withMessages(['payment' => ['Only a completed payment can be refunded.']]);
        }

        $bids = $payment->matchBids()->get()->concat($payment->leagueBids()->get());

        if ($bids->isEmpty()) {
            if ($payment->refunded_at) {
                throw ValidationException::withMessages(['payment' => ['This payment was already refunded.']]);
            }
            DB::transaction(function () use ($payment) {
                $this->ledger($payment->id, (int) $payment->amount, 'Admin refund');
            });
            $this->audit->log('admin_payment_refunded', 'payments', 'Admin refunded payment', ['payment_id' => $payment->id], $payment, userId: $admin->id);

            return ['refunded' => (int) $payment->amount, 'fee_kept' => 0];
        }

        $refunded = 0;
        $fee = 0;
        foreach ($bids as $bid) {
            $amount = $this->refundBid($bid, 'Admin refund');
            $refunded += $amount;
            $fee += $amount > 0 ? (int) $bid->fresh()->fee_amount : 0;
        }

        if ($refunded === 0) {
            throw ValidationException::withMessages(['payment' => ['Every bid in this payment was already refunded.']]);
        }
        $this->audit->log('admin_payment_refunded', 'payments', 'Admin refunded bid payment', ['payment_id' => $payment->id, 'refunded' => $refunded, 'fee_kept' => $fee], $payment, userId: $admin->id);

        return ['refunded' => $refunded, 'fee_kept' => $fee];
    }

    private function ledger(?string $paymentId, int $amount, string $reason, array $meta = []): void
    {
        if (! $paymentId) {
            return;
        }

        $payment = Payment::find($paymentId);
        if (! $payment) {
            return;
        }

        $newTotal = (int) $payment->refunded_amount + $amount;
        $payment->update([
            'refunded_amount' => $newTotal,
            'refunded_at'     => now(),
            // Fully refunded only when everything that can be refunded has been (the processing fee is never returned).
            'status'          => $newTotal >= (int) $payment->amount ? 'refunded' : $payment->status,
        ]);

        Transaction::create([
            'payment_id' => $payment->id,
            'status'     => 'refund',
            'provider'   => 'mpesa',
            'reference'  => $payment->reference,
            'metadata'   => ['amount' => $amount, 'reason' => $reason] + $meta,
        ]);
    }
}
