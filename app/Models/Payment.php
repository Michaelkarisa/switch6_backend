<?php

namespace App\Models;

class Payment extends BaseAppendOnlyModel
{
    protected $table = 'payments';

    protected $fillable = [
        'user_id',
        'amount',
        'currency',
        'payment_method',
        'reference',
        'transaction_code',
        'status',
        'paid_at',
        'notes',
        'phone',
        'type',
        'refunded_amount',
        'refunded_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'paid_at'    => 'datetime',
        'refunded_amount' => 'integer',
        'refunded_at' => 'datetime',
    ];

    // ── Relationships ─────────────────────────────────────────────────────

   

    public function user()
    {
        return $this->belongsTo(User::class,'user_id');
    }

    public function transactions(){

    return $this->hasMany(Transaction::class);
    }

    public function matchBids()
    {
        return $this->hasMany(MatchBid::class, 'payment_id');
    }

    public function leagueBids()
    {
        return $this->hasMany(LeagueBid::class, 'payment_id');
    }

    /** The ad (general or bid campaign) this payment is for, if any. */
    public function advertisement()
    {
        return $this->hasOne(Advertisement::class, 'payment_id');
    }

    /** The plan subscription this payment is for, if any. */
    public function subscription()
    {
        return $this->hasOne(UserPlanSubscription::class, 'payment_id');
    }
    // ── Scopes ────────────────────────────────────────────────────────────

    /**
     * Recompute this payment's status from its latest transaction record
     * and persist it. Used both by the provider callback and by manual
     * polling so the payment always mirrors the most recent transaction.
     */
    public function paymentStatus(): string
    {
        $latest = $this->transactions()->latest('created_at')->first();

        // Only a final outcome (completed / failed) changes the payment. 'queued' and 'requested' just mean
        // the STK prompt is on its way, so the payment stays 'pending' until the callback decides it.
        if (! $latest || ! in_array($latest->status, ['completed', 'failed'], true)) {
            return $this->status;
        }

        if ($latest->status !== $this->status) {
            $attributes = ['status' => $latest->status];

            if ($latest->status === 'completed') {
                $attributes['transaction_code'] = $latest->transaction_code ?? $this->transaction_code;
                $attributes['paid_at'] = $this->paid_at ?? now();
            }

            $this->update($attributes);
        }

        return $this->status;
    }
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    public function markPaid(string $transactionCode): void
    {
        $this->update([
            'status'           => 'completed',
            'transaction_code' => $transactionCode,
            'paid_at'          => now(),
        ]);
    }
}
