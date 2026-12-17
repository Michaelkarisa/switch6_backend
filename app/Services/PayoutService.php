<?php

namespace App\Services;

use App\Models\LeagueAdRevenue;
use App\Models\LeagueBid;
use App\Models\MatchAdRevenue;
use App\Models\MatchModel;
use Illuminate\Support\Facades\DB;

/** pending -> reviewing (automatic) -> disbursed -> paid (finance admin). Invoices exist from "disbursed". */
class PayoutService
{
    public const INVOICEABLE = ['disbursed', 'paid'];

    public function __construct(
        private MatchRevenueService $matches,
        private AdCampaignLifecycleService $lifecycle,
        private AdPlayService $plays,
    ) {}

    /** Scheduled: compute figures and move finished matches and leagues into review. */
    public function settle(): void
    {
        $review = ['payout_status' => 'reviewing', 'expected_payout_at' => now()->addDays((int) config('ads.payout_days', 3))->toDateString()];

        // Matches completed in the last 90 days that are not yet paid out.
        MatchModel::where('status', 'completed')->where('match_date', '>=', now()->subDays(90))->each(function ($match) use ($review) {
            $this->matches->recomputeForMatch($match);
            // A general campaign's cost per view is only final when the whole campaign has finished.
            $adIds = $this->plays->plays(null, [$match->id])->pluck('ad_id')->unique();
            $open = \App\Models\Advertisement::whereIn('id', $adIds)->where('campaign_type', 'general')
                ->whereIn('status', ['active', 'paused'])->exists();
            if (! $open) {
                MatchAdRevenue::where('match_id', $match->id)->where('payout_status', 'pending')->update($review);
            }
        });

        // League sponsorship: platform keeps 10%, the league owner gets the rest.
        $percent = (float) config('ads.league_platform_percent', 10);
        foreach (LeagueBid::whereIn('status', ['won', 'completed'])->pluck('league_id')->unique() as $leagueId) {
            $row = LeagueAdRevenue::firstOrNew(['league_id' => $leagueId]);
            if (in_array($row->payout_status, self::INVOICEABLE, true)) {
                continue;
            }
            $gross = (int) LeagueBid::where('league_id', $leagueId)->whereIn('status', ['won', 'completed'])->sum('amount');
            $platform = (int) round($gross * $percent / 100);
            $row->fill(['owner_id' => \App\Models\League::whereKey($leagueId)->value('author_id'),
                'gross_amount' => $gross, 'platform_amount' => $platform, 'owner_amount' => $gross - $platform]);
            if (($row->payout_status ?? 'pending') === 'pending' && $this->lifecycle->leagueSeasonFinished($leagueId)) {
                $row->fill($review);
            }
            $row->save();
        }
    }

    public function advance(string $kind, string $id, ?string $reference): string
    {
        return DB::transaction(function () use ($kind, $id, $reference) {
            $query = $kind === 'match' ? MatchAdRevenue::where('match_id', $id) : LeagueAdRevenue::where('league_id', $id);
            $rows = (clone $query)->lockForUpdate()->get();
            $next = ['reviewing' => 'disbursed', 'disbursed' => 'paid'][$rows->first()?->payout_status] ?? null;
            $fail = fn (string $m) => throw \Illuminate\Validation\ValidationException::withMessages(['status' => $m]);

            if (! $next) {
                $fail('Only a payout under review or already disbursed can be moved on.');
            }
            if ($next === 'disbursed') {
                if (! $reference) {
                    $fail('Enter the M-Pesa reference of the payment.');
                }
                if ($rows->sum($kind === 'match' ? 'broadcaster_amount' : 'owner_amount') < 100) {
                    $fail('The minimum payout is KES 100.');
                }
            }
            $query->update(['payout_status' => $next, $next . '_at' => now()] + ($next === 'disbursed' ? ['payout_reference' => $reference] : []));

            return $next;
        });
    }

    public function invoice(string $kind, string $id, string $userId): ?string
    {
        $rows = $kind === 'match'
            ? MatchAdRevenue::with(['match.homeClub', 'match.awayClub', 'broadcaster'])->where('match_id', $id)->where('broadcaster_id', $userId)->get()
            : LeagueAdRevenue::with('league')->where('league_id', $id)->where('owner_id', $userId)->get();
        $first = $rows->first();
        if (! $first || ! in_array($first->payout_status, self::INVOICEABLE, true)) {
            return null;
        }
        $title = $kind === 'match'
            ? ($first->match?->homeClub?->name ?? 'Home') . ' vs ' . ($first->match?->awayClub?->name ?? 'Away')
            : (string) $first->league?->name;
        $number = 'DC-' . strtoupper(substr($kind, 0, 1)) . '-' . strtoupper(substr(str_replace('-', '', $id), -10));
        $money = fn ($n) => 'KES ' . number_format($n);
        $blocks = [['DimbaCast - Revenue Invoice', 'h1'], ["Invoice number: {$number}"],
            ['Paid to: ' . \App\Models\User::whereKey($userId)->value('name')], [$title, 'h2']];
        foreach ($rows as $r) {
            $blocks[] = [$kind === 'match'
                ? ucfirst(str_replace('_', ' ', $r->period)) . ": {$r->share_percent}% of {$money($r->gross_amount)} = {$money($r->broadcaster_amount)}"
                : "League bids {$money($r->gross_amount)}, less platform share {$money($r->platform_amount)} = {$money($r->owner_amount)}"];
        }
        $blocks[] = ['Total: ' . $money($rows->sum($kind === 'match' ? 'broadcaster_amount' : 'owner_amount')), 'h2'];
        $blocks[] = ["Status: {$first->payout_status}. M-Pesa reference: {$first->payout_reference}. Disbursed: {$first->disbursed_at}"];

        return SimplePdf::render($blocks, "DimbaCast invoice {$number}");
    }
}
