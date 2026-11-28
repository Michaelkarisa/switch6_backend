<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cross-cutting platform tables: audit logs, logins, idempotency keys, notifications. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('action');
            $table->string('module')->nullable();
            $table->string('reference_id')->nullable();
            $table->text('description')->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index('user_id', 'idx_logs_user_id');
            $table->index('module', 'idx_logs_module');
            $table->index('action', 'idx_logs_action');
            $table->index('created_at', 'idx_logs_created_at');
        });

        Schema::create('logins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->timestamp('login_at')->useCurrent();
            $table->timestamps();
        });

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

        // Laravel database notifications (UUID notifiable ids).
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index('read_at', 'idx_notifications_read_at');
            $table->index(['notifiable_id', 'created_at'], 'idx_notifications_user_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('logins');
        Schema::dropIfExists('logs');
    }
};
