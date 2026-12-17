<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_events');
    }
};
