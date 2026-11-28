<?php

namespace App\Services;

use App\Models\Advertisement;
use App\Models\Payment;
use App\Models\UserPlanSubscription;

/**
 * Says what a payment was for, so the admin payments list can show it.
 *
 * A payment is always linked to what it pays for (retries reuse the same payment), so this is resolved
 * from the ad / subscription that points at it. Three batched queries for a whole page, never one per row.
 *
 * Returns, per payment id: ['kind' => subscription|advertisement|bid|other, 'label' => string, 'detail' => ?string]
 */
class PaymentPurposeService
{
    private const PERIOD_LABEL = [
        'before_match' => 'Before the match',
        'first_half'   => 'First half',
        'halftime'     => 'Halftime',
        'second_half'  => 'Second half',
        'fulltime'     => 'Full time',
    ];

    /**
     * @param  iterable<Payment>  $payments
     * @return array<string, array{kind:string,label:string,detail:?string}>
     */
    public function forPayments(iterable $payments): array
    {
        $payments = collect($payments);
        $ids = $payments->pluck('id')->filter()->values()->all();
        if (! $ids) {
            return [];
        }

        $out = [];

        // Ads and bid campaigns (soft-deleted ones included: the money still went somewhere).
        Advertisement::withTrashed()
            ->whereIn('payment_id', $ids)
            ->withCount('bids')
            ->get()
            ->each(function (Advertisement $ad) use (&$out) {
                if ($ad->campaign_type === 'bid') {
                    $out[$ad->payment_id] = [
                        'kind'   => 'bid',
                        'label'  => $ad->title,
                        'detail' => $ad->bids_count . ' slot bid' . ($ad->bids_count === 1 ? '' : 's'),
                    ];

                    return;
                }

                $slots = collect($ad->periods ?? [])->map(fn ($p) => self::PERIOD_LABEL[$p] ?? $p)->implode(', ');
                $out[$ad->payment_id] = [
                    'kind'   => 'advertisement',
                    'label'  => $ad->title,
                    'detail' => collect([
                        $slots ?: null,
                        $ad->match_count ? $ad->match_count . ' match' . ($ad->match_count === 1 ? '' : 'es') : null,
                    ])->filter()->implode(' · ') ?: null,
                ];
            });

        // Plan subscriptions.
        UserPlanSubscription::whereIn('payment_id', $ids)->with('plan')->get()->each(function ($sub) use (&$out) {
            $out[$sub->payment_id] = [
                'kind'   => 'subscription',
                'label'  => ($sub->plan->name ?? 'Plan') . ' plan',
                'detail' => $sub->quality ? $sub->quality . 'p streaming' : null,
            ];
        });

        // One-match passes.
        \App\Models\MatchPass::whereIn('payment_id', $ids)->with(['plan:id,name', 'match.homeClub:id,name', 'match.awayClub:id,name'])->get()->each(function ($pass) use (&$out) {
            $out[$pass->payment_id] = [
                'kind'   => 'subscription',
                'label'  => ($pass->plan->name ?? 'Plan') . ' match pass',
                'detail' => trim(($pass->match?->homeClub?->name ?? '') . ' vs ' . ($pass->match?->awayClub?->name ?? ''), ' vs') . ' · ' . $pass->quality . 'p',
            ];
        });

        // Nothing points at it any more (e.g. the ad was force-deleted): say what we still know.
        foreach ($payments as $p) {
            $out[$p->id] ??= [
                'kind'   => in_array($p->type, ['subscription', 'match_pass'], true) ? 'subscription' : 'advertisement',
                'label'  => $p->type === 'subscription' ? 'Plan subscription' : ($p->type === 'match_pass' ? 'Match pass' : 'Advertisement (no longer available)'),
                'detail' => null,
            ];
        }

        return $out;
    }
}
