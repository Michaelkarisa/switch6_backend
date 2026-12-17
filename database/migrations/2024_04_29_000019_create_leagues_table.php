<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('leagues');
    }
};
