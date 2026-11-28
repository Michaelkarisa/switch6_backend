<?php

namespace App\Models;

/** A league-sponsor bid for one period slot. Winners play in every match of the league. */
class LeagueBid extends BaseUuidModel
{
    protected $table = 'league_bids';

    protected $fillable = [
        'league_id', 'advertisement_id', 'user_id', 'payment_id',
        'period', 'slot_rank', 'amount', 'currency', 'status', 'fee_amount', 'refund_amount', 'refunded_at',
    ];

    protected $casts = ['amount' => 'integer', 'slot_rank' => 'integer', 'fee_amount' => 'integer', 'refund_amount' => 'integer', 'refunded_at' => 'datetime'];

    public function league()  { return $this->belongsTo(League::class); }
    public function ad()      { return $this->belongsTo(Advertisement::class, 'advertisement_id'); }
    public function user()    { return $this->belongsTo(User::class); }
    public function payment() { return $this->belongsTo(Payment::class); }

    public function scopeForPeriod($query, string $leagueId, string $period)
    {
        return $query->where('league_id', $leagueId)->where('period', $period);
    }

    public function scopeWon($query)
    {
        return $query->where('status', 'won');
    }
}
