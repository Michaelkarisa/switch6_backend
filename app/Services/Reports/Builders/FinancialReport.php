<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;

/**
 * Money in and out.
 *   admin        platform revenue: subscriptions vs ads, success rate, who pays, how revenue is shared with broadcasters
 *   broadcaster  what their matches earned from ads, against what they spend on plans / ads
 *   advertiser   what they spent on campaigns and how their payments went
 */
class FinancialReport extends AbstractReport
{
    public function key(): string { return 'financial'; }

    public function title(): string { return 'Financial report'; }

    public function description(): string
    {
        return 'Revenue and earnings trends, payment success and where the money comes from.';
    }

    public function roles(): array { return ['admin', 'broadcaster', 'advertiser']; }

    public function adminScopes(): array { return ['finance']; }

    private function mode(ReportContext $c): string
    {
        return $c->isAdmin ? 'admin' : ($c->isBroadcaster ? 'broadcaster' : 'advertiser');
    }

    protected function kpiDefs(ReportContext $c): array
    {
        return match ($this->mode($c)) {
            'admin' => [
                $this->kpi('revenue', 'Revenue', 'currency'),
                $this->kpi('transactions', 'Payments received'),
                $this->kpi('avg_payment', 'Average payment', 'currency'),
                $this->kpi('subscription_revenue', 'Plan revenue', 'currency'),
                $this->kpi('ad_revenue', 'Ad revenue', 'currency'),
                $this->kpi('success_rate', 'Payment success rate', 'percent'),
                $this->kpi('pending_amount', 'Awaiting payment', 'currency', 'neutral'),
                $this->kpi('platform_share', 'Platform share of ad revenue', 'currency'),
                $this->kpi('broadcaster_payouts', 'Owed to broadcasters', 'currency', 'neutral'),
            ],
            'broadcaster' => [
                $this->kpi('earnings', 'Ad earnings', 'currency'),
                $this->kpi('gross_ad_revenue', 'Ad revenue on your matches', 'currency'),
                $this->kpi('matches_monetised', 'Matches that earned'),
                $this->kpi('avg_per_match', 'Average per match', 'currency'),
                $this->kpi('spend', 'Spent on plans & ads', 'currency', 'neutral'),
                $this->kpi('net', 'Net (earnings − spend)', 'currency'),
            ],
            default => [
                $this->kpi('spend', 'Spent', 'currency', 'neutral'),
                $this->kpi('payments', 'Payments made'),
                $this->kpi('avg_payment', 'Average payment', 'currency', 'neutral'),
                $this->kpi('failed', 'Failed payments', 'number', 'down'),
                $this->kpi('pending_amount', 'Awaiting payment', 'currency', 'neutral'),
            ],
        };
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        [$s, $e] = $p->range();

        if ($this->mode($c) === 'admin') {
            $r = $this->one("SELECT COALESCE(SUM(amount),0) AS revenue, COUNT(*) AS tx,
                    COALESCE(SUM(CASE WHEN type IN ('subscription', 'match_pass') THEN amount ELSE 0 END),0) AS subs,
                    COALESCE(SUM(CASE WHEN type = 'advertisement' THEN amount ELSE 0 END),0) AS ads
                FROM payments WHERE status = 'completed' AND paid_at BETWEEN ? AND ?", [$s, $e]);

            $q = $this->one("SELECT COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END),0) AS ok,
                    COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END),0) AS bad,
                    COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END),0) AS pend
                FROM payments WHERE created_at BETWEEN ? AND ?", [$s, $e]);

            $m = $this->one('SELECT COALESCE(SUM(platform_amount),0) AS platform, COALESCE(SUM(broadcaster_amount),0) AS payouts
                FROM match_ad_revenues WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?', [$s, $e]);

            return [
                'revenue'              => (float) $r['revenue'],
                'transactions'         => (int) $r['tx'],
                'avg_payment'          => $this->div((float) $r['revenue'], (int) $r['tx']),
                'subscription_revenue' => (float) $r['subs'],
                'ad_revenue'           => (float) $r['ads'],
                'success_rate'         => $this->pct((int) $q['ok'], (int) $q['ok'] + (int) $q['bad']),
                'pending_amount'       => (float) $q['pend'],
                'platform_share'       => (float) $m['platform'],
                'broadcaster_payouts'  => (float) $m['payouts'],
            ];
        }

        $spend = $this->one("SELECT COALESCE(SUM(amount),0) AS spend, COUNT(*) AS n FROM payments
            WHERE user_id = ? AND status = 'completed' AND paid_at BETWEEN ? AND ?", [$c->userId, $s, $e]);

        if ($this->mode($c) === 'broadcaster') {
            $r = $this->one('SELECT COALESCE(SUM(broadcaster_amount),0) AS earned, COALESCE(SUM(gross_amount),0) AS gross,
                    COUNT(DISTINCT match_id) AS matches
                FROM match_ad_revenues WHERE broadcaster_id = ? AND deleted_at IS NULL AND created_at BETWEEN ? AND ?', [$c->userId, $s, $e]);

            return [
                'earnings'          => (float) $r['earned'],
                'gross_ad_revenue'  => (float) $r['gross'],
                'matches_monetised' => (int) $r['matches'],
                'avg_per_match'     => $this->div((float) $r['earned'], (int) $r['matches']),
                'spend'             => (float) $spend['spend'],
                'net'               => (float) $r['earned'] - (float) $spend['spend'],
            ];
        }

        $q = $this->one("SELECT COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END),0) AS bad,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END),0) AS pend
            FROM payments WHERE user_id = ? AND created_at BETWEEN ? AND ?", [$c->userId, $s, $e]);

        return [
            'spend'          => (float) $spend['spend'],
            'payments'       => (int) $spend['n'],
            'avg_payment'    => $this->div((float) $spend['spend'], (int) $spend['n']),
            'failed'         => (int) $q['bad'],
            'pending_amount' => (float) $q['pend'],
        ];
    }

    protected function sections(ReportContext $c): array
    {
        return match ($this->mode($c)) {
            'admin'       => $this->adminSections($c),
            'broadcaster' => $this->broadcasterSections($c),
            default       => $this->advertiserSections($c),
        };
    }

    // ── admin ───────────────────────────────────────────────────────────

    private function adminSections(ReportContext $c): array
    {
        $p = $c->period;
        [$s, $e] = $p->range();

        $byType = $this->rows("SELECT DATE(paid_at) AS d, type, SUM(amount) AS v FROM payments
            WHERE status = 'completed' AND paid_at BETWEEN ? AND ? GROUP BY DATE(paid_at), type", [$s, $e]);
        $subs = $ads = $all = [];
        foreach ($byType as $r) {
            $d = substr((string) $r['d'], 0, 10);
            $all[$d] = ($all[$d] ?? 0) + (float) $r['v'];
            if (in_array($r['type'], ['subscription', 'match_pass'], true)) {
                $subs[$d] = (float) $r['v'];
            } else {
                $ads[$d] = ($ads[$d] ?? 0) + (float) $r['v'];
            }
        }
        $count = $this->daily("SELECT DATE(paid_at) AS d, COUNT(*) AS v FROM payments
            WHERE status = 'completed' AND paid_at BETWEEN ? AND ? GROUP BY DATE(paid_at)", [$s, $e]);

        $byMethod = $this->rows("SELECT payment_method AS label, SUM(amount) AS total, COUNT(*) AS cnt FROM payments
            WHERE status = 'completed' AND paid_at BETWEEN ? AND ? GROUP BY payment_method ORDER BY total DESC", [$s, $e]);

        $byStatus = $this->rows('SELECT status AS label, COUNT(*) AS total FROM payments
            WHERE created_at BETWEEN ? AND ? GROUP BY status ORDER BY total DESC', [$s, $e]);

        $byPlan = $this->rows("SELECT pl.name AS label, SUM(p.amount) AS total, COUNT(*) AS cnt
            FROM payments p
            JOIN user_plan_subscriptions sub ON sub.payment_id = p.id
            JOIN plans pl ON pl.id = sub.plan_id
            WHERE p.status = 'completed' AND p.paid_at BETWEEN ? AND ?
            GROUP BY pl.id, pl.name ORDER BY total DESC", [$s, $e]);

        $byCampaign = $this->rows("SELECT a.campaign_type AS label, SUM(p.amount) AS total, COUNT(*) AS cnt
            FROM payments p JOIN advertisements a ON a.payment_id = p.id
            WHERE p.status = 'completed' AND p.paid_at BETWEEN ? AND ?
            GROUP BY a.campaign_type ORDER BY total DESC", [$s, $e]);

        $payers = $this->rows("SELECT u.name AS name, u.email AS email, SUM(p.amount) AS total, COUNT(*) AS cnt
            FROM payments p JOIN users u ON u.id = p.user_id
            WHERE p.status = 'completed' AND p.paid_at BETWEEN ? AND ?
            GROUP BY u.id, u.name, u.email ORDER BY total DESC LIMIT 10", [$s, $e]);

        $highlights = [];
        $kpi = $this->kpis($p, $c);
        if ($kpi['revenue'] > 0) {
            $subShare = $this->pct($kpi['subscription_revenue'], $kpi['revenue']);
            $highlights[] = sprintf('Plans made up %s%% of revenue and ads %s%%.', $subShare, round(100 - $subShare, 1));
        }
        if ($kpi['success_rate'] > 0 && $kpi['success_rate'] < 80) {
            $highlights[] = sprintf('Only %s%% of payment attempts succeeded. Check for failed M-Pesa prompts.', $kpi['success_rate']);
        }

        return [
            'trends' => [
                $this->trend('revenue_trend', 'Revenue', 'currency', [
                    $this->series('total', 'Total', $p->bucketize($all)),
                    $this->series('plans', 'Plans', $p->bucketize($subs)),
                    $this->series('ads', 'Ads', $p->bucketize($ads)),
                ]),
                $this->trend('payments_trend', 'Payments received', 'number', [
                    $this->series('payments', 'Payments', $p->bucketize($count)),
                ], 'bar'),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('by_method', 'Revenue by payment method', 'currency',
                    array_map(fn ($r) => ['label' => $this->nice($r['label']), 'value' => $r['total'], 'count' => (int) $r['cnt']], $byMethod)),
                $this->breakdown('by_plan', 'Plan revenue by plan', 'currency',
                    array_map(fn ($r) => ['label' => $r['label'], 'value' => $r['total'], 'count' => (int) $r['cnt']], $byPlan)),
                $this->breakdown('by_campaign', 'Ad revenue by campaign type', 'currency',
                    array_map(fn ($r) => ['label' => $r['label'] === 'bid' ? 'Slot bids' : 'Standard campaigns', 'value' => $r['total'], 'count' => (int) $r['cnt']], $byCampaign)),
                $this->breakdown('by_status', 'Payment attempts by outcome', 'number',
                    array_map(fn ($r) => ['label' => $this->nice($r['label']), 'value' => $r['total']], $byStatus)),
            ], fn ($b) => $b['rows'] !== [])),
            'tables' => [
                $this->table('top_payers', 'Top payers', [
                    $this->col('name', 'Customer'), $this->col('email', 'Email'),
                    $this->col('payments', 'Payments', 'number'), $this->col('total', 'Paid', 'currency'),
                ], array_map(fn ($r) => ['name' => $r['name'], 'email' => $r['email'], 'payments' => (int) $r['cnt'], 'total' => (float) $r['total']], $payers)),
            ],
            'highlights' => $highlights,
        ];
    }

    // ── broadcaster ─────────────────────────────────────────────────────

    private function broadcasterSections(ReportContext $c): array
    {
        $p = $c->period;
        [$s, $e] = $p->range();
        $u = $c->userId;

        $earn = $this->daily('SELECT DATE(created_at) AS d, SUM(broadcaster_amount) AS v FROM match_ad_revenues
            WHERE broadcaster_id = ? AND deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)', [$u, $s, $e]);
        $spend = $this->daily("SELECT DATE(paid_at) AS d, SUM(amount) AS v FROM payments
            WHERE user_id = ? AND status = 'completed' AND paid_at BETWEEN ? AND ? GROUP BY DATE(paid_at)", [$u, $s, $e]);

        $byPeriod = $this->rows("SELECT COALESCE(period, 'unknown') AS label, SUM(broadcaster_amount) AS total FROM match_ad_revenues
            WHERE broadcaster_id = ? AND deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY period ORDER BY total DESC", [$u, $s, $e]);

        $spendBy = $this->rows("SELECT type AS label, SUM(amount) AS total FROM payments
            WHERE user_id = ? AND status = 'completed' AND paid_at BETWEEN ? AND ? GROUP BY type ORDER BY total DESC", [$u, $s, $e]);

        $matches = $this->rows('SELECT m.id AS id, m.match_date AS match_date, hc.name AS home, ac.name AS away,
                SUM(r.gross_amount) AS gross, SUM(r.broadcaster_amount) AS earned
            FROM match_ad_revenues r
            JOIN matches m ON m.id = r.match_id
            LEFT JOIN clubs hc ON hc.id = m.home_club_id
            LEFT JOIN clubs ac ON ac.id = m.away_club_id
            WHERE r.broadcaster_id = ? AND r.deleted_at IS NULL AND r.created_at BETWEEN ? AND ?
            GROUP BY m.id, m.match_date, hc.name, ac.name
            ORDER BY earned DESC LIMIT 10', [$u, $s, $e]);

        return [
            'trends' => [
                $this->trend('earnings_trend', 'Ad earnings', 'currency', [$this->series('earnings', 'Earnings', $p->bucketize($earn))]),
                $this->trend('spend_trend', 'Spending on plans & ads', 'currency', [$this->series('spend', 'Spend', $p->bucketize($spend))], 'bar'),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('earnings_by_period', 'Earnings by ad slot', 'currency',
                    array_map(fn ($r) => ['label' => $this->nice($r['label']), 'value' => $r['total']], $byPeriod)),
                $this->breakdown('spend_by_type', 'Spending by type', 'currency',
                    array_map(fn ($r) => ['label' => $r['label'] === 'subscription' ? 'Plans' : 'Ads', 'value' => $r['total']], $spendBy)),
            ], fn ($b) => $b['rows'] !== [])),
            'tables' => [
                $this->table('top_matches', 'Top earning matches', [
                    $this->col('match', 'Match'), $this->col('date', 'Date', 'date'),
                    $this->col('gross', 'Ad revenue', 'currency'), $this->col('earned', 'Your earnings', 'currency'),
                ], array_map(fn ($r) => [
                    'match' => $this->label($r['home'], $r['away']), 'date' => $r['match_date'],
                    'gross' => (float) $r['gross'], 'earned' => (float) $r['earned'],
                ], $matches)),
            ],
        ];
    }

    // ── advertiser ──────────────────────────────────────────────────────

    private function advertiserSections(ReportContext $c): array
    {
        $p = $c->period;
        [$s, $e] = $p->range();
        $u = $c->userId;

        $spend = $this->daily("SELECT DATE(paid_at) AS d, SUM(amount) AS v FROM payments
            WHERE user_id = ? AND status = 'completed' AND paid_at BETWEEN ? AND ? GROUP BY DATE(paid_at)", [$u, $s, $e]);

        $byCampaign = $this->rows("SELECT a.campaign_type AS label, SUM(p.amount) AS total FROM payments p
            JOIN advertisements a ON a.payment_id = p.id
            WHERE p.user_id = ? AND p.status = 'completed' AND p.paid_at BETWEEN ? AND ?
            GROUP BY a.campaign_type ORDER BY total DESC", [$u, $s, $e]);

        $byStatus = $this->rows('SELECT status AS label, COUNT(*) AS total FROM payments
            WHERE user_id = ? AND created_at BETWEEN ? AND ? GROUP BY status ORDER BY total DESC', [$u, $s, $e]);

        $recent = $this->rows('SELECT p.created_at AS created_at, COALESCE(a.title, p.type) AS what, p.amount AS amount, p.status AS status
            FROM payments p LEFT JOIN advertisements a ON a.payment_id = p.id
            WHERE p.user_id = ? AND p.created_at BETWEEN ? AND ?
            ORDER BY p.created_at DESC LIMIT 10', [$u, $s, $e]);

        return [
            'trends' => [
                $this->trend('spend_trend', 'Spend', 'currency', [$this->series('spend', 'Spend', $p->bucketize($spend))], 'bar'),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('spend_by_campaign', 'Spend by campaign type', 'currency',
                    array_map(fn ($r) => ['label' => $r['label'] === 'bid' ? 'Slot bids' : 'Standard campaigns', 'value' => $r['total']], $byCampaign)),
                $this->breakdown('by_status', 'Payments by outcome', 'number',
                    array_map(fn ($r) => ['label' => $this->nice($r['label']), 'value' => $r['total']], $byStatus)),
            ], fn ($b) => $b['rows'] !== [])),
            'tables' => [
                $this->table('recent_payments', 'Latest payments', [
                    $this->col('date', 'Date', 'datetime'), $this->col('what', 'For'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('status', 'Status'),
                ], array_map(fn ($r) => [
                    'date' => $r['created_at'],
                    'what' => $r['what'] === 'subscription' ? 'Plan subscription' : ($r['what'] === 'match_pass' ? 'Match pass' : ($r['what'] === 'advertisement' ? 'Advertisement' : $r['what'])),
                    'amount' => (float) $r['amount'], 'status' => $this->nice($r['status']),
                ], $recent)),
            ],
        ];
    }
}
