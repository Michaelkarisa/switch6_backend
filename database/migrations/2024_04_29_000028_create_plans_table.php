<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 60);
            $table->string('slug', 60)->unique();                  // standard | pro
            $table->text('description')->nullable();
            $table->unsignedInteger('price')->default(0);          // KES
            $table->unsignedInteger('match_price')->nullable();      // KES for ONE match; null = monthly price / matches per month (config/billing.php)
            $table->string('currency', 10)->default('KES');
            $table->unsignedSmallInteger('duration_days')->default(30);
            $table->unsignedSmallInteger('max_matches')->nullable();   // null = unlimited
            $table->unsignedSmallInteger('max_cameras')->nullable();
            $table->json('quality')->nullable();
            $table->boolean('ads_enabled')->default(false);        // Pro: may run self-sponsorship ads (Standard: donation banners only)
            $table->boolean('analytics_enabled')->default(false);
            $table->boolean('most_popular')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
