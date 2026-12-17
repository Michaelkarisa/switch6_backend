<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LeagueAdRevenue;
use App\Models\MatchAdRevenue;
use App\Services\ApiResponseService as Api;
use App\Services\AuditLogService;
use App\Services\PayoutService;
use Illuminate\Http\Request;

class PayoutController extends Controller
{
    public function __construct(private PayoutService $payouts, private AuditLogService $audit) {}

    public function invoice(Request $request, string $kind, string $id)
    {
        $pdf = $this->payouts->invoice($kind, $id, $request->user()->id);

        return $pdf
            ? response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="invoice.pdf"', 'Cache-Control' => 'no-store'])
            : Api::notFound('The invoice is available once the review is complete.');
    }

    /** Finance: everything waiting to be disbursed or confirmed. */
    public function index()
    {
        $open = ['reviewing', 'disbursed'];
        $matches = MatchAdRevenue::with(['match.homeClub', 'match.awayClub', 'broadcaster'])->whereIn('payout_status', $open)->get()
            ->groupBy('match_id')->map(fn ($g, $id) => [
                'kind' => 'match', 'id' => $id, 'status' => $g->first()->payout_status, 'payee' => $g->first()->broadcaster?->name,
                'title' => ($g->first()->match?->homeClub?->name) . ' vs ' . ($g->first()->match?->awayClub?->name),
                'amount' => $g->sum('broadcaster_amount'),
            ])->values();
        $leagues = LeagueAdRevenue::with('league')->whereIn('payout_status', $open)->get()->map(fn ($r) => [
            'kind' => 'league', 'id' => $r->league_id, 'status' => $r->payout_status,
            'payee' => \App\Models\User::whereKey($r->owner_id)->value('name'), 'title' => $r->league?->name, 'amount' => $r->owner_amount,
        ]);

        return Api::success($matches->concat($leagues)->values(), 'Payouts fetched');
    }

    public function advance(Request $request, string $kind, string $id)
    {
        $data = $request->validate(['reference' => ['nullable', 'string', 'max:60']]);
        $status = $this->payouts->advance($kind, $id, $data['reference'] ?? null);
        $this->audit->log("payout_{$status}", 'finance', 'Payout status changed', compact('kind', 'id') + $data, $request->user());

        return Api::success(['status' => $status], 'Payout updated');
    }
}
