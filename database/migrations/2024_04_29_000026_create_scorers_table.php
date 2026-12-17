<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('scorers');
    }
};
