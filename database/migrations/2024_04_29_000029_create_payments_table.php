<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('amount');
            $table->string('currency', 10)->default('KES');
            $table->string('payment_method', 40)->default('mpesa');
            $table->string('phone', 20)->nullable();
            $table->string('type', 30)->default('subscription');   // subscription | advertisement
            $table->string('reference', 100)->nullable()->unique();
            $table->string('transaction_code', 100)->nullable()->unique();
            $table->string('status', 20)->default('pending');      // pending | completed | failed | refunded
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('refunded_amount')->default(0);   // what actually went back to the customer
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
