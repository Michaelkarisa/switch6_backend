<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * League fixtures. The league manager creates the fixture (the official league match); each club's broadcaster
 * streams their own match, which references the fixture. When those matches complete, the fixture's score is the
 * average of the linked matches' scores.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->boolean('is_league_fixture')->default(false);
            $table->uuid('league_match_id')->nullable();            // the fixture this broadcaster match belongs to
            $table->foreign('league_match_id')->references('id')->on('matches')->nullOnDelete();
            $table->index('league_match_id');
            $table->index(['league_id', 'match_date'], 'idx_matches_league_date');
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropForeign(['league_match_id']);
            $table->dropIndex('idx_matches_league_date');
            $table->dropColumn(['is_league_fixture', 'league_match_id']);
        });
    }
};
