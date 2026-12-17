<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-match slot auction (advertisers only).
        Schema::create('match_bids', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->foreignUuid('advertisement_id')->nullable()->constrained('advertisements')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('period')->nullable();                  // before_match | halftime | fulltime
            $table->unsignedTinyInteger('slot_rank')->nullable();  // 1-5 once resolved
            // pending_payment | payment_failed | pending | won | lost   (a lost bid is refunded at 95%)
            $table->string('status', 20)->default('pending_payment');
            $table->string('slot')->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('currency')->default('KES');
            $table->unsignedBigInteger('fee_amount')->default(0);      // the non-refundable 5% bid cost
            $table->unsignedBigInteger('refund_amount')->default(0);   // the 95% that went back
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['match_id', 'period', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_bids');
    }
};
