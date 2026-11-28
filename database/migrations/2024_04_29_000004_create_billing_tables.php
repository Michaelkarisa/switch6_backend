<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Plans, payments (+ provider transactions) and subscriptions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 60);
            $table->string('slug', 60)->unique();                  // standard | pro
            $table->text('description')->nullable();
            $table->unsignedInteger('price')->default(0);          // KES
            $table->string('currency', 10)->default('KES');
            $table->unsignedSmallInteger('duration_days')->default(30);
            $table->unsignedSmallInteger('max_matches')->nullable();   // null = unlimited
            $table->unsignedSmallInteger('max_cameras')->nullable();
            $table->json('quality')->nullable();
            $table->boolean('ads_enabled')->default(false);        // Pro: may run self-sponsorship ads (Standard: donation banners only)
            $table->boolean('analytics_enabled')->default(false);
            $table->boolean('most_popular')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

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

        Schema::create('transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('status', 50)->nullable();
            $table->string('transaction_code')->nullable();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('reference', 100)->nullable();
            $table->json('metadata')->nullable();
            $table->string('provider', 40)->nullable();            // mpesa | stripe | paypal
            $table->timestamps();
        });

        Schema::create('user_plan_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            // inactive | active | expired | cancelled | payment_failed
            $table->string('status', 20)->default('inactive');
            $table->unsignedSmallInteger('quality')->default(480);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expiry_warning_sent_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_plan_subscriptions');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('plans');
    }
};
