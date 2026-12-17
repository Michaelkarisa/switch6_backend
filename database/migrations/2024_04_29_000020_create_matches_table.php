<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('league_id')->nullable()->constrained('leagues')->nullOnDelete();
            $table->foreignUuid('home_club_id')->nullable()->constrained('clubs')->cascadeOnDelete();
            $table->foreignUuid('away_club_id')->nullable()->constrained('clubs')->cascadeOnDelete();
            $table->foreignUuid('referee_id')->nullable()->constrained('referees')->nullOnDelete();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('slug')->nullable();
            $table->timestamp('match_date')->nullable();
            // Derived from the scorers table (never edited directly).
            $table->integer('home_score')->default(0);
            $table->integer('away_score')->default(0);
            $table->string('status')->default('scheduled');
            $table->string('venue')->nullable();
            $table->text('highlights')->nullable();
            $table->string('replay_url', 1000)->nullable();            // HLS (.m3u8) posted by the media server once the match is completed
            $table->timestamp('replay_posted_at')->nullable();
            $table->json('streamkey')->nullable();
            $table->string('home_formation')->nullable();
            $table->string('away_formation')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->string('type')->nullable();
            // League fixtures: the league manager's official match; the broadcasters' own matches reference it.
            $table->boolean('is_league_fixture')->default(false);
            $table->uuid('league_match_id')->nullable();
            // Flagged for misconduct by a content admin: the match earns its broadcaster no ad revenue.
            $table->timestamp('flagged_at')->nullable();
            $table->text('flag_reason')->nullable();
            $table->foreignUuid('flagged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('status', 'idx_matches_status');
            $table->index('league_id', 'idx_matches_league_id');
            $table->index('author_id', 'idx_matches_author_id');
            $table->index('match_date', 'idx_matches_match_date');
            $table->index('home_club_id', 'idx_matches_home_club_id');
            $table->index('away_club_id', 'idx_matches_away_club_id');
            $table->index('referee_id', 'idx_matches_referee_id');
            $table->foreign('league_match_id')->references('id')->on('matches')->nullOnDelete();
            $table->index('league_match_id');
            $table->index(['league_id', 'match_date'], 'idx_matches_league_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matches');
    }
};
