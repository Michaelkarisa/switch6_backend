<?php

namespace App\Services\Admin;

use App\Models\LeagueBid;
use App\Models\MatchBid;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;

/** Every bid (per-match and league), newest first, searchable by advertiser, for finance admins. */
class AdminBidService
{
    public function paginate(Request $request): LengthAwarePaginator
    {
        $scope   = $request->query('scope');
        $status  = $request->query('status');
        $q       = trim((string) $request->query('q', ''));
        $perPage = max(5, min(100, (int) $request->query('per_page', 20)));
        $page    = max(1, (int) $request->query('page', 1));

        $apply = function ($query) use ($status, $q) {
            return $query
                ->when($status, fn ($w, $s) => $w->where('status', $s))
                ->when($q !== '', fn ($w) => $w->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")));
        };

        $rows = collect();
        if (! $scope || $scope === 'match') {
            $rows = $rows->concat($apply(MatchBid::with(['user:id,name,email', 'ad:id,title,ad_format', 'match.homeClub:id,name', 'match.awayClub:id,name']))->latest()->limit(500)->get()
                ->map(fn (MatchBid $b) => $this->row($b, 'match', ($b->match?->homeClub?->name ?? '—') . ' vs ' . ($b->match?->awayClub?->name ?? '—'))));
        }
        if (! $scope || $scope === 'league') {
            $rows = $rows->concat($apply(LeagueBid::with(['user:id,name,email', 'ad:id,title,ad_format', 'league:id,name']))->latest()->limit(500)->get()
                ->map(fn (LeagueBid $b) => $this->row($b, 'league', $b->league?->name ?? 'League')));
        }

        $rows = $rows->sortByDesc('created_at')->values();

        return new Paginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page);
    }

    private function row(MatchBid|LeagueBid $b, string $scope, string $target): array
    {
        return [
            'id' => $b->id, 'scope' => $scope, 'target' => $target, 'period' => $b->period,
            'advertiser' => $b->user?->name, 'email' => $b->user?->email, 'ad_title' => $b->ad?->title,
            'amount' => (int) $b->amount, 'status' => $b->status, 'slot_rank' => $b->slot_rank,
            'fee_amount' => (int) $b->fee_amount, 'refund_amount' => (int) $b->refund_amount, 'refunded_at' => $b->refunded_at,
            'payment_id' => $b->payment_id, 'created_at' => $b->created_at,
        ];
    }
}
