<?php

namespace App\Models;

class Referee extends BaseUuidModel
{
    protected $table = 'referees';

    protected $fillable = [
        'name',
        'phone',
        'nationality',
        'profile_url',
        'slug',
        'author_id',
    ];

     protected $hidden = [
        'author_id',
    ];
    public function matches()
    {
        return $this->hasMany(MatchModel::class, 'referee_id');
    }
}
