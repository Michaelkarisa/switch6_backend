<?php

namespace App\Services;

use App\Models\AdvertiserProfile;
use App\Models\League;
use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\MatchModel;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tells eligible advertisers that ad slots on a match or league are open, or closing:
 *   open  = slots just opened (kickoff more than 7 days away)
 *   7d    = closing within 7 days
 *   today = closing within 24 hours
 *   4h    = closing within 4 hours
 * A match's slots close at kickoff; a league's slots close at its next kickoff.
 *
 * Each subject gets only the notice for where it is *now* (a match created two days before kickoff gets "today"-style
 * urgency rather than a stale "open" followed by "7d"); less urgent stages are recorded as done so they never fire later.
 * Eligible = approved by vetting, licence verified where one is required, and (for leagues) an approved league sponsor.
 * Advertisers who already hold a bid on the subject are not nagged.
 */
class AdSlotNoticeService
{
    /** Most urgent first. */
    private const STAGES = ['4h', 'today', '7d', 'open'];

    public function __construct(private NotificationService $notifications) {}

    /** @return array{matches: int, leagues: int, notified: int} */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $out = ['matches' => 0, 'leagues' => 0, 'notified' => 0];

        MatchModel::query()->with(['homeClub:id,name', 'awayClub:id,name'])
            ->where('is_league_fixture', false)   // fixtures aren't streamed, so there are no slots to sell
            ->where('status', 'scheduled')->where('match_date', '>', $now)
            ->orderBy('match_date')->limit(500)->get()
            ->each(function (MatchModel $m) use ($now, &$out) {
                $n = $this->process('match', (string) $m->id, Carbon::parse($m->match_date), $now,
                    ($m->homeClub->name ?? 'Home') . ' vs ' . ($m->awayClub->name ?? 'Away'),
                    fn () => $this->eligibleForMatch((string) $m->id), "/advertisement/new");
                if ($n !== null) { $out['matches']++; $out['notified'] += $n; }
            });

        League::query()->whereHas('matches', fn ($q) => $q->where('status', 'scheduled')->where('match_date', '>', $now))
            ->with(['matches' => fn ($q) => $q->where('status', 'scheduled')->where('match_date', '>', $now)->orderBy('match_date')->limit(1)])
            ->limit(200)->get()
            ->each(function (League $l) use ($now, &$out) {
                $next = $l->matches->first();
                if (! $next) return;
                $n = $this->process('league', (string) $l->id, Carbon::parse($next->match_date), $now,
                    (string) ($l->name ?? $l->base_name), fn () => $this->eligibleForLeague((string) $l->id), '/advertisement/league');
                if ($n !== null) { $out['leagues']++; $out['notified'] += $n; }
            });

        return $out;
    }

    /** Which stage a subject closing at $closesAt is in right now. */
    public function stageFor(Carbon $closesAt, Carbon $now): string
    {
        $hours = $now->floatDiffInHours($closesAt, false);

        return match (true) {
            $hours <= 4  => '4h',
            $hours <= 24 => 'today',
            $hours <= 24 * 7 => '7d',
            default      => 'open',
        };
    }

    /** @return int|null recipients notified, or null when nothing was due. */
    private function process(string $type, string $id, Carbon $closesAt, Carbon $now, string $name, callable $recipients, string $link): ?int
    {
        $stage = $this->stageFor($closesAt, $now);
        $sent  = DB::table('ad_slot_notices')->where('subject_type', $type)->where('subject_id', $id)->pluck('stage')->all();
        if (in_array($stage, $sent, true)) return null;

        // Mark this stage and every less urgent one as done in one go (race-safe via the unique key).
        $stages = array_slice(self::STAGES, array_search($stage, self::STAGES, true));
        $fresh = 0;
        foreach ($stages as $s) {
            $fresh += DB::table('ad_slot_notices')->insertOrIgnore(['subject_type' => $type, 'subject_id' => $id, 'stage' => $s, 'recipients' => 0, 'sent_at' => now()]);
        }
        if ($fresh === 0) return null;   // another worker got there first

        $count = 0;
        $payload = $this->payload($type, $stage, $name, $closesAt, $link);
        $recipients()->chunk(200)->each(function ($chunk) use ($payload, &$count) {
            $this->notifications->notifyUsers($chunk, $payload);
            $count += $chunk->count();
        });
        DB::table('ad_slot_notices')->where('subject_type', $type)->where('subject_id', $id)->where('stage', $stage)->update(['recipients' => $count]);

        return $count;
    }

    private function payload(string $type, string $stage, string $name, Carbon $closesAt, string $link): array
    {
        $when = $closesAt->copy()->timezone(config('app.timezone'))->format('D j M, H:i');
        $what = $type === 'league' ? "League sponsorship slots for {$name}" : "Ad slots for {$name}";
        [$title, $msg, $kind, $email] = match ($stage) {
            '4h'    => ["Closing in 4 hours: {$name}", "{$what} close at {$when}. Place your bid now.", 'alert', true],
            'today' => ["Closing today: {$name}", "{$what} close at {$when}. Today is your last day to bid.", 'alert', true],
            '7d'    => ["Closing within 7 days: {$name}", "{$what} close at {$when}.", 'info', false],
            default => ["Slots open: {$name}", "{$what} are open for bidding. They close at {$when}.", 'info', false],
        };

        return ['type' => "ad_slots.{$type}.{$stage}", 'kind' => $kind, 'title' => $title, 'message' => $msg, 'link' => $link, 'email' => $email];
    }

    private function approvedAdvertisers()
    {
        return User::query()->where('status', 'active')
            ->whereIn('id', AdvertiserProfile::query()->where('vetting_status', 'approved')
                ->where(fn ($q) => $q->whereNotIn('category', AdvertiserProfile::LICENSED_CATEGORIES)->orWhereNotNull('license_verified_at'))
                ->select('user_id'));
    }

    private function eligibleForMatch(string $matchId)
    {
        return $this->approvedAdvertisers()
            ->whereNotIn('id', MatchBid::query()->where('match_id', $matchId)->whereIn('status', ['pending_payment', 'pending', 'won'])->select('user_id'))
            ->get();
    }

    private function eligibleForLeague(string $leagueId)
    {
        return $this->approvedAdvertisers()
            ->whereIn('id', AdvertiserProfile::query()->whereNotNull('league_sponsor_approved_at')->select('user_id'))
            ->whereNotIn('id', LeagueBid::query()->where('league_id', $leagueId)->whereIn('status', ['pending_payment', 'pending', 'won'])->select('user_id'))
            ->get();
    }
}
