<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\MakesSeedPayments;
use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Subscriptions belong to broadcasters (advertisers don't subscribe). A mix of active Pro, active Standard,
 * expired and unpaid ones, each backed by a payment (and its M-Pesa transaction) where money changed hands.
 */
class SubscriptionSeeder extends Seeder
{
    use PicksSeedUsers, MakesSeedPayments;

    public function run(): void
    {
        $plans = DB::table('plans')->get()->keyBy('slug');
        if ($plans->isEmpty()) {
            return;
        }

        // Cycle through outcomes so every state shows up whatever the number of broadcasters.
        $outcomes = ['active_pro', 'active_standard', 'expired', 'active_pro', 'payment_failed', 'active_standard', 'none'];

        foreach ($this->userIds('broadcaster') as $i => $userId) {
            $outcome = $outcomes[$i % count($outcomes)];
            if ($outcome === 'none') {
                continue;   // still on the free trial: no subscription row
            }

            $plan  = $plans[str_contains($outcome, 'pro') ? 'pro' : 'standard'];
            $start = $outcome === 'expired' ? now()->subDays($plan->duration_days + random_int(5, 20)) : now()->subDays(random_int(1, 20));
            $paid  = $outcome !== 'payment_failed';

            $paymentId = $this->makePayment($userId, (int) $plan->price, 'subscription', $paid ? 'completed' : 'failed', $start);

            DB::table('user_plan_subscriptions')->insert([
                'id'          => (string) Str::uuid(),
                'user_id'     => $userId,
                'plan_id'     => $plan->id,
                'payment_id'  => $paymentId,
                'status'      => match ($outcome) { 'expired' => 'expired', 'payment_failed' => 'payment_failed', default => 'active' },
                'quality'     => $this->oneOf([720, 1080, 1440]),
                'starts_at'   => $paid ? $start : null,
                'expires_at'  => $paid ? (clone $start)->addDays($plan->duration_days) : null,
                'created_at'  => $start,
                'updated_at'  => $start,
            ]);
        }
    }
}
