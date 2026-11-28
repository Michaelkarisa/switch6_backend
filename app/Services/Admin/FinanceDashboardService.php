<?php

namespace App\Services\Admin;

use App\Models\Advertisement;
use App\Models\AdvertiserProfile;
use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\Payment;
use App\Models\UserPlanSubscription;
use Illuminate\Support\Facades\DB;

/** The finance admin's home: money in, money back, subscriptions, ads and the vetting queue. */
class FinanceDashboardService
{
    public function overview(): array
    {
        $paid = Payment::where('status', 'completed');

        $byDay = Payment::where('status', 'completed')->where('paid_at', '>=', now()->subDays(13)->startOfDay())
            ->selectRaw('date(paid_at) as day, sum(amount) as total, count(*) as n')->groupBy('day')->orderBy('day')->get()
            ->map(fn ($r) => ['date' => (string) $r->day, 'total' => (int) $r->total, 'transactions' => (int) $r->n])->all();

        $bidStats = fn (string $model) => [
            'won'     => $model::where('status', 'won')->count(),
            'lost'    => $model::where('status', 'lost')->count(),
            'pending' => $model::where('status', 'pending')->count(),
            'failed'  => $model::where('status', 'payment_failed')->count(),
        ];

        return [
            'revenue' => [
                'today'           => (int) (clone $paid)->whereDate('paid_at', today())->sum('amount'),
                'this_month'      => (int) (clone $paid)->whereYear('paid_at', now()->year)->whereMonth('paid_at', now()->month)->sum('amount'),
                'total'           => (int) (clone $paid)->sum('amount'),
                'refunded'        => (int) Payment::sum('refunded_amount'),
                // The 5% kept from every refunded bid.
                'bid_cost_kept'   => (int) MatchBid::sum('fee_amount') + (int) LeagueBid::sum('fee_amount'),
                'by_day'          => $byDay,
            ],
            'payments' => [
                'pending' => Payment::where('status', 'pending')->count(),
                'failed_7d' => Payment::where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count(),
                'recent' => Payment::with('user:id,name,email')->latest()->limit(8)->get(['id', 'user_id', 'amount', 'type', 'status', 'created_at'])->all(),
            ],
            'subscriptions' => [
                'active'        => UserPlanSubscription::where('status', 'active')->count(),
                'by_plan'       => UserPlanSubscription::where('user_plan_subscriptions.status', 'active')
                    ->join('plans', 'plans.id', '=', 'user_plan_subscriptions.plan_id')->selectRaw('plans.name as plan, count(*) as n')->groupBy('plans.name')->pluck('n', 'plan'),
                'expiring_7d'   => UserPlanSubscription::where('status', 'active')->whereBetween('expires_at', [now(), now()->addDays(7)])->count(),
                'new_this_month' => UserPlanSubscription::whereYear('created_at', now()->year)->whereMonth('created_at', now()->month)->count(),
            ],
            'ads' => [
                'active'   => Advertisement::where('status', 'active')->count(),
                'pending'  => Advertisement::where('status', 'pending')->count(),
                'stopped'  => Advertisement::where('status', 'stopped')->count(),
                'by_type'  => Advertisement::where('status', 'active')->selectRaw('campaign_type, count(*) as n')->groupBy('campaign_type')->pluck('n', 'campaign_type'),
            ],
            'bids' => [
                'match'  => $bidStats(MatchBid::class),
                'league' => $bidStats(LeagueBid::class),
                'value_open' => (int) MatchBid::where('status', 'pending')->sum('amount') + (int) LeagueBid::where('status', 'pending')->sum('amount'),
            ],
            'vetting' => [
                'pending'         => AdvertiserProfile::where('vetting_status', 'pending')->count(),
                'license_pending' => AdvertiserProfile::whereIn('category', AdvertiserProfile::LICENSED_CATEGORIES)->where('vetting_status', 'approved')->whereNull('license_verified_at')->count(),
                'league_applications' => AdvertiserProfile::whereNotNull('league_sponsor_requested_at')->whereNull('league_sponsor_approved_at')->where('vetting_status', 'approved')->count(),
                'suspended'       => AdvertiserProfile::where('vetting_status', 'suspended')->count(),
                'oldest_waiting'  => AdvertiserProfile::where('vetting_status', 'pending')->oldest()->limit(5)->get(['id', 'user_id', 'business_name', 'category', 'created_at'])->all(),
            ],
        ];
    }
}
