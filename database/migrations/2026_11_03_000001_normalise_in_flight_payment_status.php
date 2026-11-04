<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Payment::paymentStatus() used to copy the latest *transaction* status onto the payment, so a payment whose
 * STK prompt had been accepted ended up as 'requested' (or 'queued') instead of 'pending'. Those are not final
 * outcomes: put them back to 'pending' so they show up as awaiting payment and can be retried or verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('payments')->whereIn('status', ['queued', 'requested'])->update(['status' => 'pending']);
    }

    public function down(): void
    {
        // Not reversible: the original value is not kept.
    }
};
