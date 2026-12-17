<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Services\PlanSubscriptionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * How many matches does a club on this platform really play a month? Per-match prices are the monthly price divided by
 * that number (config/billing.php), so this replaces the estimate with measured data.
 */
class MatchesPerMonth extends Command
{
    protected $signature = 'billing:matches-per-month {--months=3 : How many recent months to look at}';
    protected $description = 'Measure matches per club owner per month (by League / Cup / Friendly) and suggest per-match prices.';

    public function handle(): int
    {
        $months = max(1, (int) $this->option('months'));
        $from   = now()->subMonths($months)->startOfDay();

        $rows = DB::table('matches')
            ->whereNull('deleted_at')->where('is_league_fixture', false)->where('status', '!=', 'cancelled')
            ->whereBetween('match_date', [$from, now()])
            ->selectRaw('author_id, COALESCE(NULLIF(type, \'\'), \'Unspecified\') AS kind, COUNT(*) AS n')
            ->groupBy('author_id', 'kind')->get();

        if ($rows->isEmpty()) {
            $this->warn("No matches in the last {$months} month(s). Using the estimate in config/billing.php: "
                . PlanSubscriptionService::matchesPerMonth() . ' a month.');

            return self::SUCCESS;
        }

        $perOwner = $rows->groupBy('author_id')->map(fn ($g) => $g->sum('n'))->sort()->values();
        $owners   = $perOwner->count();
        $mean     = $perOwner->sum() / $owners / $months;
        $median   = $perOwner->get(intdiv($owners - 1, 2)) / $months;

        $this->info("Last {$months} month(s), {$owners} club owners with at least one match");
        $this->table(['Kind', 'Matches', 'Per owner per month'], $rows->groupBy('kind')->map(fn ($g, $k) => [
            $k, $g->sum('n'), number_format($g->sum('n') / $owners / $months, 2),
        ])->values()->all());
        $this->line(sprintf('Average: %.2f matches per owner per month (median %.2f)', $mean, $median));
        $this->line('Currently configured: ' . PlanSubscriptionService::matchesPerMonth() . ' (BILLING_MATCHES_PER_MONTH)');

        $this->newLine();
        $this->info(sprintf('Per-match prices if matches per month = %.1f', $mean));
        $this->table(['Plan', 'Monthly', 'Per match'], Plan::where('is_active', true)->where('price', '>', 0)->get()->map(fn ($p) => [
            $p->name, 'KES ' . number_format($p->price), 'KES ' . number_format((int) (round($p->price / max(1.0, $mean) / 5) * 5)),
        ])->all());
        $this->line('Set BILLING_MATCHES_PER_MONTH in .env to use a figure.');

        return self::SUCCESS;
    }
}
