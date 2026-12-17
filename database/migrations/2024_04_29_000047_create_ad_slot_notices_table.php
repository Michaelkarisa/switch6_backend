<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Remembers which "ad slots open / closing" notice was already sent for a match or league, so advertisers are never told twice. */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_slot_notices', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 10);              // match | league
            $table->uuid('subject_id');
            $table->string('stage', 10);                     // open | 7d | today | 4h
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamp('sent_at')->useCurrent();
            $table->unique(['subject_type', 'subject_id', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_slot_notices');
    }
};
