<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Stream sessions/events, view counts and broadcaster ranking. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stream_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->foreignUuid('other_match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->string('status')->default('live');
            $table->string('match_period')->nullable();
            $table->foreignUuid('broadcaster_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('members')->nullable();
            $table->string('current_streamer')->nullable();
            $table->json('platform_targets')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stream_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable();
            $table->foreignUuid('session_id')->nullable()->constrained('stream_sessions')->nullOnDelete();
            $table->string('type')->nullable();                    // goal | card | substitute | switch | ad | ...
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at');
            $table->index(['session_id', 'occurred_at']);
        });

        Schema::create('match_views', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->string('platform')->nullable();
            $table->unsignedBigInteger('view_count')->default(0);
            $table->integer('minute')->default(0);
            $table->timestamp('created_at');
            $table->index(['match_id', 'platform', 'created_at']);
        });

        Schema::create('broadcaster_ranks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('broadcaster_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('points', 12, 4)->default(0);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcaster_ranks');
        Schema::dropIfExists('match_views');
        Schema::dropIfExists('stream_events');
        Schema::dropIfExists('stream_sessions');
    }
};
