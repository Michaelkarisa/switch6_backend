<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clubs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('display_name', 10);
            $table->string('city', 100)->nullable();
            $table->unsignedInteger('founded_year')->nullable();
            $table->string('stadium')->nullable();
            $table->string('slug')->nullable();
            $table->integer('jersey_color')->nullable();
            $table->integer('gk_jersey_color')->nullable();          // goalkeeper shirt, 0xRRGGBB
            $table->string('logo_url')->nullable();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            // Who may modify this club's data (and its players): owner | selected | any
            $table->string('edit_policy', 20)->default('owner');
            $table->timestamps();
            $table->softDeletes();
            $table->index('author_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clubs');
    }
};
