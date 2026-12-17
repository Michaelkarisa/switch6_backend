<?php

namespace App\Models;

class LeagueAdRevenue extends BaseUuidModel
{
    protected $table = 'league_ad_revenues';
    protected $guarded = ['id'];
    protected $casts = ['gross_amount' => 'integer', 'platform_amount' => 'integer', 'owner_amount' => 'integer',
        'expected_payout_at' => 'date:Y-m-d', 'disbursed_at' => 'datetime', 'paid_at' => 'datetime'];

    public function league()
    {
        return $this->belongsTo(League::class, 'league_id');
    }
}
