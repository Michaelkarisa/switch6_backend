<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotency: the client derives the key from the request data (same data → same key),
        // the server stores the first response against it and replays it for any repeat.
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->string('id', 64);                              // sha-256 hex, or a legacy UUID
            $table->uuid('user_id')->nullable();
            $table->string('request_fingerprint', 64)->nullable(); // sha-256 of method + path + body, computed server-side
            $table->longText('response');
            $table->unsignedSmallInteger('status_code')->default(200);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->primary(['id']);
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index('user_id');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
