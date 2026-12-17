<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
    }

    public function down(): void
    {
        Schema::dropIfExists('logs');
    }
};
