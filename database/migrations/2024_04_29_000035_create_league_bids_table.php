<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // League sponsorship auction: one bid per (league, period); winners play in EVERY match of the league.
        Schema::create('league_bids', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('league_id')->constrained('leagues')->cascadeOnDelete();
            $table->foreignUuid('advertisement_id')->nullable()->constrained('advertisements')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('period');                              // before_match | first_half | halftime | second_half | fulltime
            $table->unsignedTinyInteger('slot_rank')->nullable();
            // pending_payment | payment_failed | pending | won | completed (season over) | lost
            $table->string('status', 20)->default('pending_payment');
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('currency')->default('KES');
            $table->unsignedBigInteger('fee_amount')->default(0);
            $table->unsignedBigInteger('refund_amount')->default(0);
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['league_id', 'period', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('league_bids');
    }
};
