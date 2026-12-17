<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StreamEvent extends Model
{
    protected $table = 'stream_events';

    use HasFactory;

    /**
     * No created_at/updated_at columns on this table — only occurred_at.
     */
    public $timestamps = false;

    /** Where in the match an event can happen. Same names the ad system and stream sessions use, plus extra time and penalties. */
    public const PERIODS = ['before_match', 'first_half', 'halftime', 'second_half', 'extra_time', 'penalties', 'fulltime'];

    protected $fillable = [
        'match_id',
        'session_id',
        'type',
        'payload',
        'viewers',
        'match_time',     // seconds since kick-off (a 90-minute match runs 0-5400)
        'match_period',
        'occurred_at',    // when the SERVER received it
    ];

    protected $casts = [
        'payload'     => 'array',
        'viewers'     => 'array',
        'match_time'  => 'integer',
        'occurred_at' => 'datetime',
    ];

    /** The match minute is worked out from match_time, so the two can never disagree. */
    protected $appends = ['minute', 'minute_label'];

    public function getMinuteAttribute(): ?int
    {
        return $this->match_time === null ? null : intdiv($this->match_time, 60);
    }

    public function getMinuteLabelAttribute(): ?string
    {
        return self::minuteLabel($this->match_time, $this->match_period);
    }

    /**
     * 1950 seconds into the first half is 32'. Time past the end of a period reads as stoppage time:
     * 47 minutes in the first half is 45+2', 93 minutes in the second half is 90+3'.
     */
    public static function minuteLabel(?int $seconds, ?string $period = null): ?string
    {
        if ($seconds === null) {
            return null;
        }
        $minute = intdiv($seconds, 60);
        $end = match ($period) { 'first_half' => 45, 'second_half' => 90, 'extra_time' => 120, default => null };

        return ($end !== null && $minute >= $end) ? "{$end}+" . ($minute - $end) . "'" : "{$minute}'";
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(StreamSession::class, 'session_id');
    }
}
