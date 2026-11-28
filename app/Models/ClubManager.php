<?php

namespace App\Models;

class ClubManager extends BaseUuidModel
{
    protected $table = 'club_managers';


  protected $fillable = [
        'name',
        'phone',
        'nationality',
        'profile_url',
        'club_id',
        'role',
        'author_id',
        'slug',
    ];

     protected $hidden = [
        'author_id',
    ];

    public function club(){

    return $this->belongsTo(Club::class,'club_id');
    }

}