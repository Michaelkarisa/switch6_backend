<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Proof that an erasure happened (accountability), holding NO personal data: the subject is a one-way hash.
        Schema::create('data_erasure_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_hash', 64)->index();
            $table->string('role', 30)->nullable();
            $table->string('reason', 40)->default('user_request');
            $table->text('erased');       // what was deleted
            $table->text('retained');     // what was kept, and why
            $table->timestamp('erased_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_erasure_log');
    }
};
