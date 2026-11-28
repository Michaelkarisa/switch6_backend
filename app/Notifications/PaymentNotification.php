<?php

namespace App\Notifications;

use App\Models\Payment;

class PaymentNotification extends LoggedNotification
{
    public function __construct(public Payment $payment, public ?string $oldStatus, public string $newStatus, public ?string $detail = null) {}

    public function payload(): array
    {
        $what = $this->payment->type === 'advertisement' ? 'advertisement' : 'plan';
        $kind = match ($this->newStatus) { 'completed' => 'success', 'failed' => 'alert', default => 'payment' };

        return [
            'type'       => 'payment.status.updated',
            'kind'       => $kind,
            'title'      => match ($this->newStatus) {
                'completed' => 'Payment received', 'failed' => 'Payment failed', 'refunded' => 'Refund processed', default => 'Payment updated',
            },
            'message'    => $this->detail ?? "Your {$what} payment of KES " . number_format((int) $this->payment->amount) . " is {$this->newStatus}.",
            'payment_id' => $this->payment->id,
            'old_status' => $this->oldStatus,
            'new_status' => $this->newStatus,
            'amount'     => (int) $this->payment->amount,
        ];
    }
}
