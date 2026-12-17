<?php

namespace App\Services;

use App\Models\StreamEvent;
use App\Models\StreamSession;

/**
 * Best estimate of the match minute right now, for stamping audience samples.
 * Uses the latest stream event that carries the match clock (match_time) and adds the wall-clock time since it.
 * It is an approximation: it keeps counting through a halftime break until the next event arrives.
 */
class MatchMinuteResolver
{
    public function forMatch(string $matchId): int
    {
        $sessionId = StreamSession::where('match_id', $matchId)->latest('created_at')->value('id');
        if (! $sessionId) {
            return 0;
        }

        $event = StreamEvent::where('session_id', $sessionId)->whereNotNull('match_time')
            ->latest('occurred_at')->first(['match_time', 'occurred_at']);
        if (! $event) {
            return 0;
        }

        $elapsed = max(0, $event->occurred_at->diffInSeconds(now()));

        return intdiv($event->match_time + $elapsed, 60);
    }
}
