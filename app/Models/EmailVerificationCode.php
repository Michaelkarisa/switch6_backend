<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailVerificationCode extends Model
{
    protected $table = 'email_verification_codes';

    protected $fillable = ['email', 'code_hash', 'attempts', 'expires_at', 'sent_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'sent_at'    => 'datetime',
        'attempts'   => 'integer',
    ];
}
