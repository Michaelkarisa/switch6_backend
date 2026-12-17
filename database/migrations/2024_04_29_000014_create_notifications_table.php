<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
    }
};
