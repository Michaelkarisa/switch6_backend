<?php

namespace App\Services;

use App\Models\StreamEvent;
use App\Models\StreamSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Collection;

class StreamEventService
{
    /** A cached audience sample older than this is refreshed from the platform right after the response. */
    private const STALE_AFTER_SECONDS = 15;

    public function __construct(private ViewerSnapshotService $snapshots, private FacebookViewsService $facebook)
    {
    }

    /**
     * @return Collection|null Null signals "session not found" to the caller.
     */

    public function getForMatch(string $match_id): ?Collection
    {
        $sessionId = StreamSession::where('match_id', $match_id)->value('id');

        if (!$sessionId) {
            return null;
        }

        // In match order (by match time), then by when the server received them. Events without a match time come last.
        return StreamEvent::where('session_id', $sessionId)
            ->orderByRaw('match_time IS NULL')->orderBy('match_time')->orderBy('occurred_at')
            ->get();
    }

    public function create(array $data): StreamEvent
    {
        $session = StreamSession::find($data['session_id']);
        $matchId = $data['match_id'] ?? $session?->match_id;

        // Audience at this moment, from the samples already stored (no platform call, so the app is never kept waiting).
        $viewers = $matchId ? $this->snapshots->forMatch($matchId) : null;

        $event = StreamEvent::create([
            'match_id'           => $matchId,
            'session_id'         => $data['session_id'],
            'type'               => $data['type'] ?? null,
            'payload'            => $data['payload'] ?? [],
            'viewers'            => $viewers,
            // match_time: seconds since kick-off, sent by the app that runs the match clock.
            'match_time'         => $data['match_time'] ?? null,
            'match_period'       => $data['match_period'] ?? $session?->match_period,
            // occurred_at is always the server's clock, never the client's.
            'occurred_at'        => now(),
        ]);

        $this->refreshAfterResponse($event, $session);

        return $event;
    }

    /**
     * If the cached sample is stale (or missing) for a Facebook stream, poll Facebook once the response has gone
     * out and update this event, so the numbers are from within seconds of the event.
     */
    private function refreshAfterResponse(StreamEvent $event, ?StreamSession $session): void
    {
        $platforms = array_keys($event->viewers['platforms'] ?? []);
        if (! $session || ! $event->match_id || ! in_array('facebook', $platforms, true)) {
            return;
        }
        $age = $this->snapshots->oldestAge($event->viewers);
        if ($age !== null && $age <= self::STALE_AFTER_SECONDS) {
            return;
        }

        // terminating() runs after the response is sent, without serialising anything (unlike a queued closure).
        app()->terminating(function () use ($event, $session) {
            try {
                $this->facebook->pollMatch($event->match_id, $session->broadcaster_id);
                $event->update(['viewers' => $this->snapshots->forMatch($event->match_id)]);
            } catch (\Throwable $e) {
                Log::warning('Stream event viewer refresh failed', ['event' => $event->id, 'error' => $e->getMessage()]);
            }
        });
    }

    public function delete(string $id): int
    {
        return StreamEvent::where('id', $id)->delete();
    }
}
