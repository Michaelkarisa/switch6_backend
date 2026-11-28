<?php

namespace App\Services;

use App\Models\MatchModel;
use App\Models\MatchPass;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PlanSubscriptionService
{
    public function __construct(private AuditLogService $audit, private PaymentService $payment) {}

    /** Plans a user can buy, cheapest first. */
    public function activePlans()
    {
        return Plan::where('is_active', true)->orderBy('price')->get();
    }

    /**
     * Extra cost per quality tier above the plan's base price. 480p is
     * included free; each step up costs more. Video/stream quality on
     * the plan card checkboxes maps directly to this.
     */
    /** Clubs play about one match a week, so a match's video-quality charge is a quarter of the monthly one. */
    public const MATCHES_PER_MONTH = 4;

    public const QUALITY_SURCHARGE = [
        480  => 0,
        720  => 100,
        1080 => 200,
        1440 => 300, // 2K
        2160 => 400, // 4K
    ];

    /**
     * Subscribe a user to a plan. The subscription is created INACTIVE and
     * only flips to active once the payment is confirmed by the provider
     * callback (see PaymentService::activateSubscription()). Any currently
     * active subscription is only cancelled at that point too, so a
     * pending/failed payment never costs the user their current plan.
     */
    public function subscribe(User $user, array $data): array
    {
        $plan = Plan::findOrFail($data['plan_id']);
        $quality = (int) ($data['quality'] ?? 480);

        if (! array_key_exists($quality, self::QUALITY_SURCHARGE)) {
            throw ValidationException::withMessages([
                'quality' => ['Quality must be one of: '.implode(', ', array_keys(self::QUALITY_SURCHARGE)).'.'],
            ]);
        }

        return DB::transaction(function () use ($user, $plan, $data, $quality) {
            $amount = $plan->price + self::QUALITY_SURCHARGE[$quality];

            $pay = [
                'details'  => $data['details'] ?? [],
                'method'   => $data['method'] ?? 'mpesa',
                'type'     => 'subscription',
                'amount'   => $amount,
                'currency' => $plan->currency ?? 'KES',
            ];

            $paymentId = $this->payment->pay($user, $pay);

            if (! $paymentId) {
                throw ValidationException::withMessages([
                    'payment' => ['Could not initiate payment. Please try again.'],
                ]);
            }

            Log::info("subscription payment queued, payment_id: {$paymentId}");

            $sub = UserPlanSubscription::create([
                'user_id'    => $user->id,
                'plan_id'    => $plan->id,
                'payment_id' => $paymentId,
                'status'     => 'inactive', // becomes 'active' once payment confirms
                'starts_at'  => null,
                'expires_at' => null,
                'quality'    => $quality,
            ]);

            $this->audit->log(
                'subscription_requested',
                'plans',
                "User requested subscription to plan: {$plan->name}",
                ['plan_id' => $plan->id, 'quality' => $quality, 'amount' => $amount],
                $sub,
                userId: $user->id,
            );

            return [
                'message' => 'Subscription created — complete the payment prompt on your phone to activate it.',
                'data'    => $sub->load('plan')->toArray(),
            ];
        });
    }

    /**
     * Buy a pass for ONE match (pay as you go): the plan's per-match price plus the video-quality charge.
     * The pass is created INACTIVE and turns active when the M-Pesa callback confirms the payment, exactly like a
     * subscription. Only the match's own broadcaster can buy it, and only for a match that hasn't finished.
     */
    public function buyMatchPass(User $user, array $data): array
    {
        $plan    = Plan::where('is_active', true)->findOrFail($data['plan_id']);
        $match   = MatchModel::findOrFail($data['match_id']);
        $quality = (int) ($data['quality'] ?? 480);

        if ($plan->match_price === null) {
            throw ValidationException::withMessages(['plan_id' => ['This plan is only sold monthly.']]);
        }
        if (! array_key_exists($quality, self::QUALITY_SURCHARGE)) {
            throw ValidationException::withMessages(['quality' => ['Quality must be one of: ' . implode(', ', array_keys(self::QUALITY_SURCHARGE)) . '.']]);
        }
        if ($match->author_id !== $user->id) {
            throw ValidationException::withMessages(['match_id' => ['You can only buy a pass for your own match.']]);
        }
        if ($match->is_league_fixture || ! in_array($match->status, ['scheduled', 'live'], true)) {
            throw ValidationException::withMessages(['match_id' => ['A pass is for a match that is scheduled or live.']]);
        }
        if (MatchPass::where('user_id', $user->id)->where('match_id', $match->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['match_id' => ['This match already has a pass.']]);
        }

        return DB::transaction(function () use ($user, $plan, $match, $data, $quality) {
            // Per match, the quality charge is the monthly charge divided by 4 (720p +25, 1080p +50, 1440p +75, 4K +100).
            $amount = (int) $plan->match_price + (int) round(self::QUALITY_SURCHARGE[$quality] / self::MATCHES_PER_MONTH);

            $paymentId = $this->payment->pay($user, [
                'details'  => $data['details'] ?? [],
                'method'   => $data['method'] ?? 'mpesa',
                'type'     => 'match_pass',
                'amount'   => $amount,
                'currency' => $plan->currency ?? 'KES',
            ]);
            if (! $paymentId) {
                throw ValidationException::withMessages(['payment' => ['Could not initiate payment. Please try again.']]);
            }

            // A retry for the same match reuses its unpaid pass instead of piling up new ones.
            $pass = MatchPass::updateOrCreate(
                ['user_id' => $user->id, 'match_id' => $match->id],
                ['plan_id' => $plan->id, 'payment_id' => $paymentId, 'quality' => $quality, 'amount' => $amount, 'status' => 'inactive', 'activated_at' => null],
            );

            $this->audit->log('match_pass_requested', 'plans', "User requested a {$plan->name} pass for a match",
                ['match_id' => $match->id, 'plan_id' => $plan->id, 'quality' => $quality, 'amount' => $amount], $pass, userId: $user->id);

            return [
                'message' => 'Complete the payment prompt on your phone to unlock this match.',
                'data'    => $pass->load(['plan', 'match'])->toArray(),
            ];
        });
    }

    /** The user's passes, newest first. */
    public function passes(User $user): array
    {
        return MatchPass::with(['plan:id,name,slug', 'match.homeClub:id,name', 'match.awayClub:id,name'])
            ->where('user_id', $user->id)->latest()->get()->toArray();
    }

    /**
     * Cancel a subscription immediately.
     */
    public function cancel(UserPlanSubscription $sub): UserPlanSubscription
    {
        $sub->update([
            'status'       => 'cancelled',
            'cancelled_at' => now(),
        ]);

        $this->audit->log(
            'cancelled',
            'plans',
            'Subscription cancelled',
            ['subscription_id' => $sub->id],
            userId: $sub->user_id,
        );

        return $sub->fresh();
    }

    /**
     * Return the current active subscription for a user, or null.
     */
    public function current(User $user): array
    {
        $userSub = UserPlanSubscription::with('plan')
            ->where('user_id', $user->id)
            ->active()
            ->latest('starts_at')
            ->first();

        return $userSub ? $userSub->toArray() : [];
    }

    /**
     * Full subscription history for a user.
     */
    public function history(User $user): array
    {
        return UserPlanSubscription::with('plan')
            ->where('user_id', $user->id)
            ->latest()
            ->get()
            ->toArray();
    }
}
