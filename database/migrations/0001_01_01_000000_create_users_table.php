<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 255);
            $table->string('phone', 20)->nullable()->unique();
            $table->string('email', 100)->nullable()->unique();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();
            $table->boolean('isverified')->default(false);
            $table->timestamp('verification_date')->nullable();
            $table->string('status', 20)->default('active');      // active | suspended | inactive
            // broadcaster | advertiser | superadmin | admin_finance | admin_content
            $table->string('role', 50)->nullable();
            $table->float('rank')->nullable();
            $table->string('game_type')->nullable()->default('football');
            $table->string('country')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
            $table->index('role');
            $table->index('status');
        });

        // Per-user preferences (GET/PUT /v1/user/settings)
        Schema::create('settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('match_notifications')->default(true);
            $table->boolean('email_notifications')->default(true);
            $table->boolean('lineup_auto_save')->default(true);
            $table->string('theme', 20)->default('light');         // light | dark | night
            $table->string('language', 10)->default('en');
            $table->string('timezone', 40)->default('Africa/Nairobi');
            $table->timestamps();
        });

        // Extra onboarding for advertisers: what they will advertise, licensing, vetting.
        Schema::create('advertiser_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('business_name', 150);
            // betting | alcohol | telecom | finance | retail | fmcg | education | health | automotive | other
            $table->string('category', 40);
            $table->text('advertising_summary');                   // what the advertiser will promote
            $table->string('website')->nullable();
            $table->string('license_number', 100)->nullable();     // required when category = betting
            $table->string('license_path')->nullable();            // uploaded copy of the licence
            $table->timestamp('license_verified_at')->nullable();
            $table->foreignUuid('license_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('policy_accepted_at');               // accepted the "ads outside your declared topic" rules
            // Every advertiser starts 'pending'. An admin checks the details are real (and the licence, for betting)
            // before any ad can run: pending -> approved | rejected. A violation later -> suspended (ads stopped,
            // account suspended, no refunds).
            $table->string('vetting_status', 20)->default('pending');
            $table->timestamp('vetted_at')->nullable();
            $table->foreignUuid('vetted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('vetting_notes')->nullable();             // reason given on rejection
            $table->text('violation_reason')->nullable();
            $table->timestamp('violation_at')->nullable();
            // League sponsorship is vetted: apply → finance admin approves.
            $table->timestamp('league_sponsor_requested_at')->nullable();
            $table->timestamp('league_sponsor_approved_at')->nullable();
            $table->foreignUuid('league_sponsor_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('category');
            $table->index('vetting_status');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('advertiser_profiles');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('users');
    }
};
