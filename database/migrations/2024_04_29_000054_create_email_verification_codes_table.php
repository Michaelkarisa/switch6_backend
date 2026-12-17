<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One live code per email. The code itself is stored hashed, never in plain text.
        Schema::create('email_verification_codes', function (Blueprint $table) {
            $table->id();
            $table->string('email', 100)->unique();
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('sent_at');
            $table->timestamps();
        });

        // Accounts that existed before email verification was introduced are grandfathered in,
        // otherwise every current user would be locked out at their next login.
        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_codes');
    }
};
