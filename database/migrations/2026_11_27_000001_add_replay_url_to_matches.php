<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->string('replay_url', 1000)->nullable();        // HLS (.m3u8) posted by the media server once the match is completed
            $table->timestamp('replay_posted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['replay_url', 'replay_posted_at']);
        });
    }
};
