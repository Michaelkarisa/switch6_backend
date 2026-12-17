<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An admin checks a customer's M-Pesa receipt before confirming a payment by hand.
 * Safaricom's Transaction Status API answers asynchronously, so a verification starts `pending` and is completed by the callback.
 */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_verifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('receipt', 40);
            $table->string('status', 20)->default('pending');        // pending | verified | unconfirmed | rejected
            $table->text('summary')->nullable();
            $table->json('checks')->nullable();
            $table->string('conversation_id', 100)->nullable()->index();   // Safaricom's OriginatorConversationID
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['payment_id', 'receipt']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_verifications');
    }
};
