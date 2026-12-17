<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
    }

    public function down(): void
    {
        Schema::dropIfExists('advertisements');
    }
};
