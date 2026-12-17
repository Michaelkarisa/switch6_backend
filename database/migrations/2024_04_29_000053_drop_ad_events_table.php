<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Ads are part of the video stream, so every ad play is a stream event (type 'ad'). ad_events is no longer used. */
    public function up(): void
    {
        Schema::dropIfExists('ad_events');
    }

    public function down(): void
    {
        Schema::create('ad_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('advertisement_id')->nullable();
            $table->uuid('match_id')->nullable();
            $table->string('event_type')->nullable();
            $table->string('period')->nullable();
            $table->unsignedInteger('play_time')->nullable();
            $table->unsignedInteger('view_count')->nullable();
            $table->string('platform')->nullable();
            $table->timestamps();
        });
    }
};
