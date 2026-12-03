<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In-app notifications for users (Laravel database notification channel).
 */
return new class extends Migration
{
    /**
     * Laravel's standard database-notifications table
     * (used by the Notifiable trait on User and App\Models\Notification).
     */
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();

                $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_notifiable_read_at_index');
            });
        }
    }

    /**
     * Drop the notifications table.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
