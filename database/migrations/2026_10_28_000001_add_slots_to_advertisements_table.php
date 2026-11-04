<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * General campaigns can now be bought by slot and match count:
 *  - periods:     which slots the ad plays in (before_match | halftime | fulltime)
 *  - match_count: how many matches it is shown in before it stops being picked
 *
 * Both are nullable, so existing ads (flat price, any period) keep working unchanged.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('advertisements', function (Blueprint $table) {
            $table->json('periods')->nullable()->after('period');
            $table->unsignedSmallInteger('match_count')->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('advertisements', function (Blueprint $table) {
            $table->dropColumn(['periods', 'match_count']);
        });
    }
};
