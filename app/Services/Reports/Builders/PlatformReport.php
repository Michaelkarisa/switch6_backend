<?php

namespace App\Services\Reports\Builders;

use App\Services\Reports\AbstractReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportPeriod;

/** Admin only: how the platform itself is growing: users, logins, subscriptions, ads and matches. */
class PlatformReport extends AbstractReport
{
    public function key(): string { return 'platform'; }

    public function title(): string { return 'Platform growth'; }

    public function description(): string
    {
        return 'New users, activity, subscriptions, ads and matches over time.';
    }

    public function roles(): array { return ['admin']; }

    protected function kpiDefs(ReportContext $c): array
    {
        return [
            $this->kpi('new_users', 'New users'),
            $this->kpi('active_users', 'Users who logged in'),
            $this->kpi('new_subscriptions', 'New subscriptions'),
            $this->kpi('cancellations', 'Subscriptions cancelled', 'number', 'down'),
            $this->kpi('new_ads', 'New ad campaigns'),
            $this->kpi('matches_created', 'Matches created'),
        ];
    }

    protected function kpis(ReportPeriod $p, ReportContext $c): array
    {
        $b = $p->range();
        $n = fn (string $sql) => (int) ($this->one($sql, $b)['n'] ?? 0);

        return [
            'new_users'         => $n('SELECT COUNT(*) AS n FROM users WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?'),
            'active_users'      => $n('SELECT COUNT(DISTINCT user_id) AS n FROM logins WHERE login_at BETWEEN ? AND ?'),
            'new_subscriptions' => $n("SELECT COUNT(*) AS n FROM user_plan_subscriptions
                WHERE deleted_at IS NULL AND status IN ('active','expired','cancelled') AND created_at BETWEEN ? AND ?"),
            'cancellations'     => $n('SELECT COUNT(*) AS n FROM user_plan_subscriptions WHERE deleted_at IS NULL AND cancelled_at BETWEEN ? AND ?'),
            'new_ads'           => $n('SELECT COUNT(*) AS n FROM advertisements WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?'),
            'matches_created'   => $n('SELECT COUNT(*) AS n FROM matches WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?'),
        ];
    }

    protected function sections(ReportContext $c): array
    {
        $p = $c->period;
        $b = $p->range();
        $now = date('Y-m-d H:i:s');
        $in7 = date('Y-m-d H:i:s', strtotime('+7 days'));

        $users = $this->daily('SELECT DATE(created_at) AS d, COUNT(*) AS v FROM users WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)', $b);
        $subs  = $this->daily("SELECT DATE(created_at) AS d, COUNT(*) AS v FROM user_plan_subscriptions
            WHERE deleted_at IS NULL AND status IN ('active','expired','cancelled') AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)", $b);
        $ads   = $this->daily('SELECT DATE(created_at) AS d, COUNT(*) AS v FROM advertisements WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)', $b);
        $logins = $this->daily('SELECT DATE(login_at) AS d, COUNT(*) AS v FROM logins WHERE login_at BETWEEN ? AND ? GROUP BY DATE(login_at)', $b);

        $named = fn (array $rows, ?callable $f = null) => array_map(fn ($r) => ['label' => $f ? $f($r['label']) : $this->nice($r['label']), 'value' => $r['total']], $rows);

        $usersByRole = $this->rows("SELECT COALESCE(role, 'unknown') AS label, COUNT(*) AS total FROM users WHERE deleted_at IS NULL GROUP BY role ORDER BY total DESC");
        $newByRole   = $this->rows("SELECT COALESCE(role, 'unknown') AS label, COUNT(*) AS total FROM users
            WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY role ORDER BY total DESC", $b);
        $byPlan      = $this->rows("SELECT pl.name AS label, COUNT(*) AS total FROM user_plan_subscriptions s JOIN plans pl ON pl.id = s.plan_id
            WHERE s.deleted_at IS NULL AND s.status = 'active' AND s.expires_at > ? GROUP BY pl.id, pl.name ORDER BY total DESC", [$now]);
        $subStatus   = $this->rows('SELECT status AS label, COUNT(*) AS total FROM user_plan_subscriptions WHERE deleted_at IS NULL GROUP BY status ORDER BY total DESC');
        $adStatus    = $this->rows('SELECT status AS label, COUNT(*) AS total FROM advertisements WHERE deleted_at IS NULL GROUP BY status ORDER BY total DESC');

        $newest = $this->rows('SELECT name, email, role, created_at FROM users WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ? ORDER BY created_at DESC LIMIT 10', $b);

        $highlights = [];
        $exp = (int) ($this->one("SELECT COUNT(*) AS n FROM user_plan_subscriptions WHERE deleted_at IS NULL AND status = 'active' AND expires_at BETWEEN ? AND ?", [$now, $in7])['n'] ?? 0);
        if ($exp > 0) {
            $highlights[] = sprintf('%d subscription%s expire in the next 7 days.', $exp, $exp === 1 ? '' : 's');
        }
        $susp = (int) ($this->one("SELECT COUNT(*) AS n FROM users WHERE deleted_at IS NULL AND status = 'suspended'")['n'] ?? 0);
        if ($susp > 0) {
            $highlights[] = sprintf('%d account%s currently suspended.', $susp, $susp === 1 ? ' is' : 's are');
        }

        return [
            'trends' => [
                $this->trend('growth_trend', 'Growth', 'number', [
                    $this->series('users', 'New users', $p->bucketize($users)),
                    $this->series('subscriptions', 'New subscriptions', $p->bucketize($subs)),
                    $this->series('ads', 'New ad campaigns', $p->bucketize($ads)),
                ]),
                $this->trend('logins_trend', 'Logins', 'number', [$this->series('logins', 'Logins', $p->bucketize($logins))], 'bar'),
            ],
            'breakdowns' => array_values(array_filter([
                $this->breakdown('users_by_role', 'All users by role', 'number', $named($usersByRole)),
                $this->breakdown('new_by_role', 'New users by role (this period)', 'number', $named($newByRole)),
                $this->breakdown('subs_by_plan', 'Active subscriptions by plan (now)', 'number', $named($byPlan, fn ($l) => (string) $l)),
                $this->breakdown('sub_status', 'Subscriptions by status', 'number', $named($subStatus)),
                $this->breakdown('ad_status', 'Ad campaigns by status', 'number', $named($adStatus)),
            ], fn ($x) => $x['rows'] !== [])),
            'tables' => [
                $this->table('newest_users', 'Newest users', [
                    $this->col('name', 'Name'), $this->col('email', 'Email'), $this->col('role', 'Role'), $this->col('joined', 'Joined', 'date'),
                ], array_map(fn ($r) => ['name' => $r['name'], 'email' => $r['email'], 'role' => $this->nice($r['role']), 'joined' => $r['created_at']], $newest)),
            ],
            'highlights' => $highlights,
        ];
    }
}
