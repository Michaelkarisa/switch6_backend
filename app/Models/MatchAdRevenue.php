<?php

namespace App\Models;

class MatchAdRevenue extends BaseUuidModel
{
    protected $table = 'match_ad_revenues';

    protected $fillable = [
        'match_id',
        'broadcaster_id',
        'period',
        'gross_amount',
        'broadcaster_amount',
        'platform_amount',
        'withheld_amount',
        'withheld_reason',
        'share_percent',
        'currency',
        'payout_status', 'expected_payout_at', 'disbursed_at', 'paid_at', 'payout_reference',
    ];

    protected $casts = [
        'gross_amount'       => 'integer',
        'broadcaster_amount' => 'integer',
        'platform_amount'    => 'integer',
        'withheld_amount'    => 'integer',
        'share_percent'      => 'float',
        'expected_payout_at' => 'date:Y-m-d',
        'disbursed_at'       => 'datetime',
        'paid_at'            => 'datetime',
    ];

    public function match()
    {
        return $this->belongsTo(MatchModel::class, 'match_id');
    }

    public function broadcaster()
    {
        return $this->belongsTo(User::class, 'broadcaster_id');
    }
}
