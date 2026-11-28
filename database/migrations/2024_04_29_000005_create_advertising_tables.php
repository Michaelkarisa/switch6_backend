<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advertisements, ad events, per-match bids, per-league sponsor bids and revenue split.
 *
 * Ad formats (same for advertisers and broadcasters):
 *   video   full screen, 1080p preferred (1920x1080, 16:9)
 *   image   takes 1/3 of the screen width: 427 x 720 minimum (portrait strip)
 *   banner  4:3 landscape-ish card (width > height) for pay-bill / till / donation details
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertisements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            // general = advertiser buys slots | bid = per-match auction | league = league sponsor
            // self = broadcaster promotes on their own matches
            $table->string('campaign_type', 20)->default('general');
            $table->foreignUuid('broadcaster_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('slug')->nullable();
            $table->string('title');
            $table->string('file_type', 20);                       // image | video (banners are images)
            $table->string('ad_format', 10)->default('image');     // video | image | banner
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('file_path');
            $table->unsignedInteger('duration')->default(15);
            $table->unsignedInteger('price')->nullable();
            $table->string('period')->nullable();                  // legacy single slot
            $table->json('periods')->nullable();                   // before_match | halftime | fulltime
            $table->unsignedSmallInteger('match_count')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status')->default('active');           // pending | active | paused | expired | payment_failed
            $table->json('target_tags')->nullable();
            $table->string('content_category', 40)->nullable();    // must match the advertiser's declared category
            $table->string('banner_type', 20)->nullable();         // paybill | till | donation | custom
            $table->json('banner_details')->nullable();            // {paybill, account, till, message, ...}
            $table->text('stopped_reason')->nullable();            // set when an admin stops the ad for a policy violation
            $table->timestamp('stopped_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['user_id', 'status']);
            $table->index('broadcaster_id');
            $table->index(['campaign_type', 'status']);
        });

        Schema::create('ad_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('advertisement_id');
            $table->uuid('match_id')->nullable();
            $table->string('event_type', 30);                      // injected | played | completed
            $table->string('period')->nullable();
            $table->unsignedInteger('play_time')->nullable();
            $table->unsignedInteger('view_count')->nullable();
            $table->string('platform')->nullable();
            $table->timestamps();
            $table->foreign('advertisement_id')->references('id')->on('advertisements')->cascadeOnDelete();
            $table->foreign('match_id')->references('id')->on('matches')->nullOnDelete();
            $table->index('advertisement_id', 'idx_ad_events_advertisement_id');
            $table->index('match_id', 'idx_ad_events_match_id');
        });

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

        Schema::create('match_ad_revenues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignUuid('broadcaster_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('period')->nullable();
            $table->unsignedBigInteger('gross_amount')->default(0);
            $table->unsignedBigInteger('broadcaster_amount')->default(0);
            $table->unsignedBigInteger('platform_amount')->default(0);
            $table->decimal('share_percent', 5, 2)->default(50);
            $table->string('currency', 10)->default('KES');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['match_id', 'period'], 'uniq_match_period_revenue');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_ad_revenues');
        Schema::dropIfExists('league_bids');
        Schema::dropIfExists('match_bids');
        Schema::dropIfExists('ad_events');
        Schema::dropIfExists('advertisements');
    }
};
