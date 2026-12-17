<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Published versions are never edited: a change is a new row.
        Schema::create('legal_documents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type', 20);              // terms | privacy
            $t->string('version', 20);
            $t->string('title', 120);
            $t->date('effective_date');
            $t->longText('sections');            // JSON [{id,title,html}]
            $t->text('summary')->nullable();     // JSON [string]
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['type', 'version']);
        });

        foreach (glob(database_path('seeders/data/legal-*.json')) as $file) {
            foreach (json_decode(file_get_contents($file), true) as $d) {
                DB::table('legal_documents')->insert([
                    'id' => (string) Str::uuid(), 'type' => $d['type'], 'version' => $d['version'], 'title' => $d['title'],
                    'effective_date' => $d['effective_date'], 'sections' => json_encode($d['sections']), 'summary' => json_encode($d['summary']),
                ]);
            }
        }

        Schema::table('user_consents', function (Blueprint $t) {
            $t->foreignUuid('terms_document_id')->nullable()->constrained('legal_documents');
            $t->foreignUuid('privacy_document_id')->nullable()->constrained('legal_documents');
        });

        // Link earlier acceptances to the exact text of the version they recorded.
        foreach (DB::table('legal_documents')->get() as $doc) {
            DB::table('user_consents')->where('type', 'terms_privacy')->where('version', $doc->version)
                ->update(["{$doc->type}_document_id" => $doc->id]);
        }

        $payout = function (Blueprint $t) {
            $t->string('payout_status', 20)->default('pending')->index();   // pending | reviewing | disbursed | paid
            $t->date('expected_payout_at')->nullable();
            $t->timestamp('disbursed_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->string('payout_reference', 60)->nullable();
        };

        Schema::table('match_ad_revenues', $payout);

        Schema::create('league_ad_revenues', function (Blueprint $t) use ($payout) {
            $t->uuid('id')->primary();
            $t->foreignUuid('league_id')->constrained('leagues')->cascadeOnDelete();
            $t->foreignUuid('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedBigInteger('gross_amount')->default(0);
            $t->unsignedBigInteger('platform_amount')->default(0);
            $t->unsignedBigInteger('owner_amount')->default(0);
            $payout($t);
            $t->timestamps();
            $t->unique('league_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('league_ad_revenues');
        Schema::table('match_ad_revenues', fn (Blueprint $t) => $t->dropColumn(['payout_status', 'expected_payout_at', 'disbursed_at', 'paid_at', 'payout_reference']));
        Schema::table('user_consents', function (Blueprint $t) {
            $t->dropConstrainedForeignId('terms_document_id');
            $t->dropConstrainedForeignId('privacy_document_id');
        });
        Schema::dropIfExists('legal_documents');
    }
};
