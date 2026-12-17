<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stream_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->nullable();
            $table->foreignUuid('session_id')->nullable()->constrained('stream_sessions')->nullOnDelete();
            $table->string('type')->nullable();                    // goal | card | substitute | switch | ad | ...
            $table->json('payload')->nullable();
            // WHERE in the match it happened: seconds since kick-off. A 90-minute match runs 0 to 5400 (plus stoppage time).
            $table->unsignedInteger('match_time')->nullable();
            $table->string('match_period', 30)->nullable();        // before_match | first_half | halftime | second_half | extra_time | penalties | fulltime
            // WHEN the server received it: the wall clock, to the millisecond. Used to order events and to find the moment in the recording.
            $table->timestamp('occurred_at', 3);
            $table->index(['session_id', 'occurred_at']);
            $table->index(['match_id', 'match_time']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stream_events');
    }
};
