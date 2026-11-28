<?php

namespace App\Models;

/** A one-match purchase: the plan's per-match price plus the video quality, valid for that match only. */
class MatchPass extends BaseUuidModel
{
    protected $table = 'match_passes';

    protected $fillable = ['user_id', 'match_id', 'plan_id', 'payment_id', 'quality', 'amount', 'status', 'activated_at'];

    protected $casts = [
        'quality'      => 'integer',
        'amount'       => 'integer',
        'activated_at' => 'datetime',
    ];

    public function plan()  { return $this->belongsTo(Plan::class); }
    public function match() { return $this->belongsTo(MatchModel::class, 'match_id'); }
    public function user()  { return $this->belongsTo(User::class); }

    /** Paid for, and the match has not finished yet. */
    public function scopeUsable($q)
    {
        return $q->where('status', 'active')
            ->whereHas('match', fn ($m) => $m->whereIn('status', ['scheduled', 'live']));
    }
}
