<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A content admin can flag a match for misconduct. Sponsors may find it undisciplined and bad for their brand, so a
 * flagged match earns its broadcaster no ad revenue. The amount that would have been paid is kept in `withheld_amount`
 * so it is visible (to the broadcaster and to finance) and can be restored if the flag is cleared.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->timestamp('flagged_at')->nullable();
            $table->text('flag_reason')->nullable();
            $table->foreignUuid('flagged_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('match_ad_revenues', function (Blueprint $table) {
            $table->unsignedInteger('withheld_amount')->default(0)->after('platform_amount');
        });
    }

    public function down(): void
    {
        Schema::table('match_ad_revenues', function (Blueprint $table) {
            $table->dropColumn('withheld_amount');
        });
        Schema::table('matches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('flagged_by');
            $table->dropColumn(['flagged_at', 'flag_reason']);
        });
    }
};
