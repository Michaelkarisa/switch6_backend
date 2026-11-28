<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pay per match. Grassroots clubs play about one match a week and buy things as they need them, so besides the
 * monthly plans a club can buy a pass for ONE match: the plan's per-match price plus the video-quality charge.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('match_price')->nullable()->after('price');   // KES for one match; null = not sold per match
        });
        DB::table('plans')->where('slug', 'standard')->whereNull('match_price')->update(['match_price' => 250]);
        DB::table('plans')->where('slug', 'pro')->whereNull('match_price')->update(['match_price' => 500]);

        Schema::create('match_passes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignUuid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->unsignedSmallInteger('quality')->default(480);
            $table->unsignedInteger('amount');                         // what was charged: match price + quality
            $table->string('status', 20)->default('inactive');         // inactive until the payment is confirmed
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['user_id', 'match_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_passes');
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('match_price');
        });
    }
};
