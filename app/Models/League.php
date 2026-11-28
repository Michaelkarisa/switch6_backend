<?php

namespace App\Models;

class League extends BaseUuidModel
{
    protected $table = 'leagues';

    protected $fillable = [
        'base_name', 'season', 'name', 'base_short_name', 'short_name', 'slug', 'type',
        'region', 'country', 'tier', 'teams_count', 'start_date', 'end_date', 'description',
        'logo_url', 'animated_logo_url', 'timestamp', 'author_id',
    ];

    protected $casts = [
        'timestamp'   => 'datetime',
        'start_date'  => 'date:Y-m-d',
        'end_date'    => 'date:Y-m-d',
        'tier'        => 'integer',
        'teams_count' => 'integer',
    ];

    protected $hidden = ['author_id'];

    /** "Football Kenya Federation Shield Cup" + "2026/2027" -> the full name shown everywhere. */
    public static function fullName(string $base, string $season): string
    {
        return trim($base . ' ' . $season);
    }

    public function matches()
    {
        return $this->hasMany(MatchModel::class);
    }

    public function bids()
    {
        return $this->hasMany(LeagueBid::class);
    }
}
