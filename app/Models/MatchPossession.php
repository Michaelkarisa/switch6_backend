<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchPossession extends BaseAppendOnlyModel
{
    protected $table = 'match_possessions';

    use HasFactory;

    /**
     * `updated_at` doesn't exist on this table (rows are append-only
     * samples) — only `created_at`, set explicitly since $timestamps is off.
     */
    public $timestamps = false;

    protected $fillable = [
        'match_id',
        'minute',
        'home',
        'away',
        'created_at',
    ];

    protected $casts = [
        'home'  => 'integer',
        'away' => 'integer',
        'minute' => 'integer',
        'created_at'  => 'datetime',
    ];

    public function possession(): BelongsTo
    {
        return $this->belongsTo(MatchModel::class, 'match_id');
    }
}
