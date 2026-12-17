<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AccountDeletionCode extends Model
{
    use HasUuids;

    protected $table = 'account_deletion_codes';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['user_id', 'code_hash', 'attempts', 'expires_at', 'sent_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'sent_at'    => 'datetime',
        'attempts'   => 'integer',
    ];
}
