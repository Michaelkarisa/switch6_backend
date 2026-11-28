<?php

namespace Database\Seeders\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Inserts a payment and (when it succeeded) its M-Pesa transaction, returning the payment id. */
trait MakesSeedPayments
{
    protected function makePayment(string $userId, int $amount, string $type, string $status = 'completed', ?\DateTimeInterface $at = null): string
    {
        $at    ??= now()->subDays(random_int(1, 25));
        $id      = (string) Str::uuid();
        $phone   = ltrim((string) DB::table('users')->where('id', $userId)->value('phone'), '+');
        $ref     = 'SW6-' . strtoupper(Str::random(10));
        $code    = $status === 'completed' || $status === 'refunded' ? 'S' . strtoupper(Str::random(9)) : null;

        DB::table('payments')->insert([
            'id'               => $id,
            'user_id'          => $userId,
            'amount'           => $amount,
            'currency'         => 'KES',
            'payment_method'   => 'mpesa',
            'phone'            => $phone,
            'type'             => $type,
            'reference'        => $ref,
            'transaction_code' => $code,
            'status'           => $status,
            'paid_at'          => $code ? $at : null,
            'created_at'       => $at,
            'updated_at'       => $at,
        ]);

        DB::table('transactions')->insert([
            'id'               => (string) Str::uuid(),
            'status'           => $status,
            'transaction_code' => $code,
            'payment_id'       => $id,
            'reference'        => $ref,
            'provider'         => 'mpesa',
            'metadata'         => json_encode(['phone' => $phone, 'amount' => $amount, 'type' => $type]),
            'created_at'       => $at,
            'updated_at'       => $at,
        ]);

        return $id;
    }
}
