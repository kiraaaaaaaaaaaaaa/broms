<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per task per day an overdue reminder went out. The unique index is
 * what guarantees bro360:send-overdue-reminders never reminds twice a day,
 * even if the scheduler runs it more than once.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_overdue_reminders')) {
            return;
        }

        Schema::create('task_overdue_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->date('sent_on');
            $table->unsignedSmallInteger('days_overdue')->default(0);
            // Comma-separated user ids that were notified, for audit.
            $table->string('notified_user_ids')->nullable();
            $table->timestamps();

            $table->unique(['task_id', 'sent_on']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_overdue_reminders');
    }
};
