<?php

namespace App\Models;

class PaymentVerification extends BaseUuidModel
{
    protected $table = 'payment_verifications';

    protected $fillable = ['payment_id', 'requested_by', 'receipt', 'status', 'summary', 'checks', 'conversation_id', 'completed_at'];

    protected $casts = [
        'checks'       => 'array',
        'completed_at' => 'datetime',
    ];

    public function payment() { return $this->belongsTo(Payment::class); }
}
