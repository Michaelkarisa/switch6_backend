<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-user preferences (GET/PUT /v1/user/settings)
        Schema::create('settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('match_notifications')->default(true);
            $table->boolean('email_notifications')->default(true);
            $table->boolean('lineup_auto_save')->default(true);
            $table->string('theme', 20)->default('light');         // light | dark | night
            $table->string('language', 10)->default('en');
            $table->string('timezone', 40)->default('Africa/Nairobi');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
