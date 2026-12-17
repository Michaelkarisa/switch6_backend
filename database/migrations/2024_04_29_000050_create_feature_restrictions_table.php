<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admins can switch a platform feature off to stop misuse: for every broadcaster, for one broadcaster, or for the
 * broadcasters that meet a criterion (for example they also stream to YouTube or Facebook).
 * A restriction is never deleted: lifting it records who lifted it and why.
 */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_restrictions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('feature', 40);                        // match_revenue | self_ads | …
            $table->string('scope', 20);                          // all | broadcaster | criteria
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();   // scope = broadcaster
            $table->json('criteria')->nullable();                 // scope = criteria, e.g. {"streams_to": ["youtube", "facebook"]}
            $table->text('reason');                               // shown to the broadcaster
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->text('lift_note')->nullable();
            $table->timestamps();
            $table->index(['feature', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_restrictions');
    }
};
