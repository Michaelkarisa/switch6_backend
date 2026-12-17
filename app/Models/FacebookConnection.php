<?php

namespace App\Models;

class FacebookConnection extends BaseUuidModel
{
    protected $table = 'facebook_connections';

    protected $fillable = [
        'user_id', 'page_id', 'page_name', 'page_access_token',
        'status', 'last_error', 'last_polled_at',
    ];

    protected $hidden = ['page_access_token'];

    protected $casts = [
        'page_access_token' => 'encrypted',
        'last_polled_at'    => 'datetime',
    ];
}
