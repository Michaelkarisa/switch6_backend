<?php

namespace App\Models;

class PlayerHistory extends BaseAppendOnlyModel
{
    protected $table = 'player_history';

    protected $fillable = [
        'author_id',
        'player_id',
        'club_id',
        'joined_at',
        'left_at',
        'note',
    ];

    protected $casts = [
        'left_at' => 'datetime',
        'joined_at' => 'datetime'
    ];
   

    public function player()
    {
        return $this->belongsTo(Player::class,'player_id');
    }



    public function club()
    {
        return $this->belongsTo(Club::class, 'club_id');
    }
}
