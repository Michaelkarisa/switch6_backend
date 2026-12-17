<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stream_events', function (Blueprint $table) {
            // Audience at the moment of the event, kept per platform (facebook / youtube) and never added together.
            $table->json('viewers')->nullable()->after('payload');
        });
    }

    public function down(): void
    {
        Schema::table('stream_events', function (Blueprint $table) {
            $table->dropColumn('viewers');
        });
    }
};
