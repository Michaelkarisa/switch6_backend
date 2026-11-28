<?php

namespace App\Models;

class Setting extends BaseAppendOnlyModel
{
    protected $table = 'settings';

    public const DEFAULTS = [
        'match_notifications' => true,
        'email_notifications' => true,
        'lineup_auto_save'    => true,
        'theme'               => 'light',
        'language'            => 'en',
        'timezone'            => 'Africa/Nairobi',
    ];

    protected $fillable = [
        'user_id',
        'match_notifications',
        'email_notifications',
        'lineup_auto_save',
        'theme',
        'language',
        'timezone',
    ];

    protected $casts = [
        'match_notifications' => 'boolean',
        'email_notifications' => 'boolean',
        'lineup_auto_save'    => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
