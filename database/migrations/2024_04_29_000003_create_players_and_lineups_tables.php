<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Players, their club history, cards, lineups, scorers and shared lineups. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('players', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('nick_name', 20)->nullable();
            $table->foreignUuid('club_id')->nullable()->constrained('clubs')->cascadeOnDelete();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('position', 50)->nullable();
            $table->unsignedInteger('age')->nullable();
            $table->string('nationality')->nullable();
            $table->unsignedInteger('jersey_number')->nullable();
            $table->decimal('market_value', 14, 2)->nullable();
            $table->string('slug')->nullable();
            $table->string('role')->nullable();
            $table->string('profile_url')->nullable();
            $table->json('attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('club_id', 'idx_players_club_id');
        });

        // One row per spell at a club (a transfer closes the open row and opens a new one).
        Schema::create('player_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('player_id')->constrained('players')->cascadeOnDelete();
            $table->foreignUuid('club_id')->nullable()->constrained('clubs')->nullOnDelete();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['player_id', 'joined_at']);
        });

        Schema::create('player_cards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('player_id')->nullable()->constrained('players')->cascadeOnDelete();
            $table->foreignUuid('league_id')->nullable()->constrained('leagues')->cascadeOnDelete();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->cascadeOnDelete();
            $table->unsignedSmallInteger('minute')->nullable();
            $table->string('card')->default('None');               // None | Yellow | Red
            $table->timestamps();
            $table->softDeletes();
            $table->index('player_id');
        });

        Schema::create('lineups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->cascadeOnDelete();
            $table->foreignUuid('player_id')->nullable()->constrained('players')->cascadeOnDelete();
            $table->foreignUuid('club_id')->nullable()->constrained('clubs')->cascadeOnDelete();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('position', 50)->nullable();
            $table->boolean('is_starter')->default(true);
            $table->integer('minute_in')->nullable();
            $table->integer('minute_out')->nullable();
            $table->timestamps();
            $table->unique(['match_id', 'player_id']);
            $table->index('match_id', 'idx_lineups_match_id');
            $table->index('club_id', 'idx_lineups_club_id');
        });

        // Goals. matches.home_score / away_score are computed from these rows.
        Schema::create('scorers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->cascadeOnDelete();
            $table->foreignUuid('player_id')->nullable()->constrained('players')->cascadeOnDelete();
            $table->foreignUuid('club_id')->nullable()->constrained('clubs')->cascadeOnDelete();
            $table->integer('minute')->nullable();
            $table->string('goal_type')->default('regular');       // regular | penalty | own_goal | free_kick
            $table->foreignUuid('assist_player_id')->nullable()->constrained('players')->nullOnDelete();
            $table->timestamps();
            $table->index('match_id', 'idx_scorers_match_id');
            $table->index('player_id', 'idx_scorers_player_id');
        });

        Schema::create('share_lineups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('recepient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('club_id')->nullable()->constrained('clubs')->nullOnDelete();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->string('status', 20)->default('pending');      // pending | imported
            $table->timestamp('imported_at')->nullable();
            $table->foreignUuid('imported_into_match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_lineups');
        Schema::dropIfExists('scorers');
        Schema::dropIfExists('lineups');
        Schema::dropIfExists('player_cards');
        Schema::dropIfExists('player_history');
        Schema::dropIfExists('players');
    }
};
