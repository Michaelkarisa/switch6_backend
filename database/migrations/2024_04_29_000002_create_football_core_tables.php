<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Referees, clubs (+ who may edit them), club managers, leagues, matches, possession. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('phone', 30)->nullable();
            $table->string('nationality', 100)->nullable();
            $table->string('profile_url')->nullable();
            $table->string('slug')->nullable();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('clubs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('display_name', 10);
            $table->string('city', 100)->nullable();
            $table->unsignedInteger('founded_year')->nullable();
            $table->string('stadium')->nullable();
            $table->string('slug')->nullable();
            $table->integer('jersey_color')->nullable();
            $table->string('logo_url')->nullable();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            // Who may modify this club's data (and its players): owner | selected | any
            $table->string('edit_policy', 20)->default('owner');
            $table->timestamps();
            $table->softDeletes();
            $table->index('author_id');
        });

        // Broadcasters the owner has allowed to edit a club when edit_policy = 'selected'.
        Schema::create('club_editors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('club_id')->constrained('clubs')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['club_id', 'user_id']);
        });

        Schema::create('club_managers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('phone', 30)->nullable();
            $table->string('nationality', 100)->nullable();
            $table->string('role')->nullable();
            $table->string('profile_url')->nullable();
            $table->string('slug')->nullable();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('club_id')->nullable()->constrained('clubs')->nullOnDelete();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('leagues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Full names are stored (name = base_name + season) so every list and match shows
            // "Football Kenya Federation Shield Cup 2026/2027" without any extra work.
            $table->string('base_name', 100);                       // Football Kenya Federation Shield Cup
            $table->string('season', 9);                            // 2026  or  2026/2027
            $table->string('name', 120)->nullable();                // base_name + season
            $table->string('base_short_name', 30)->nullable();      // FKF Shield Cup
            $table->string('short_name', 40)->nullable();           // base_short_name + season
            $table->string('slug')->nullable();
            $table->string('type', 50)->nullable();                 // League | Cup | Friendly
            $table->string('region', 100)->nullable();              // e.g. Nairobi, Coast, National
            $table->string('country', 100)->default('Kenya');
            $table->unsignedTinyInteger('tier')->nullable();        // 1 = top division
            $table->unsignedSmallInteger('teams_count')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->text('description')->nullable();
            $table->string('logo_url')->nullable();                 // uploaded image
            $table->string('animated_logo_url')->nullable();        // optional uploaded animated logo (gif / webp)
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('timestamp')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['base_name', 'season']);
            $table->index('region');
        });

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
            $table->json('streamkey')->nullable();
            $table->string('home_formation')->nullable();
            $table->string('away_formation')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->string('type')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('status', 'idx_matches_status');
            $table->index('league_id', 'idx_matches_league_id');
            $table->index('author_id', 'idx_matches_author_id');
            $table->index('match_date', 'idx_matches_match_date');
            $table->index('home_club_id', 'idx_matches_home_club_id');
            $table->index('away_club_id', 'idx_matches_away_club_id');
            $table->index('referee_id', 'idx_matches_referee_id');
        });

        Schema::create('match_possessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->integer('minute')->nullable();
            $table->integer('home')->default(0);
            $table->integer('away')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_possessions');
        Schema::dropIfExists('matches');
        Schema::dropIfExists('leagues');
        Schema::dropIfExists('club_managers');
        Schema::dropIfExists('club_editors');
        Schema::dropIfExists('clubs');
        Schema::dropIfExists('referees');
    }
};
