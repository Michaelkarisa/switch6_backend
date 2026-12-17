<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per Facebook Page a broadcaster has connected (a contractor may connect Pages for several clubs). The Page access token is stored encrypted (model cast).
        Schema::create('facebook_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('page_id');
            $table->string('page_name')->nullable();
            $table->text('page_access_token');
            $table->string('status')->default('active'); // active | revoked | error
            $table->string('last_error')->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['user_id', 'page_id']);
            $table->index(['status']);
        });

        // Says what a sample means so concurrent and total figures are never mixed up.
        Schema::table('match_views', function (Blueprint $table) {
            $table->string('metric', 20)->default('concurrent')->after('platform'); // concurrent | total
            $table->string('source_id')->nullable()->after('metric');                // e.g. Facebook live_video id
        });
    }

    public function down(): void
    {
        Schema::table('match_views', function (Blueprint $table) {
            $table->dropColumn(['metric', 'source_id']);
        });
        Schema::dropIfExists('facebook_connections');
    }
};
