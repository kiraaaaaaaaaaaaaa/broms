<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per reminder sent by bro360:send-upcoming-reminders
 * (kind = task_due_soon, activity_starting or todo_due). The unique index
 * makes sure a user gets each reminder at most once a day, even if the
 * scheduler runs the command twice.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('scheduled_reminders')) {
            return;
        }

        Schema::create('scheduled_reminders', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);
            $table->unsignedBigInteger('remindable_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('sent_on');
            $table->timestamps();

            $table->unique(['kind', 'remindable_id', 'user_id', 'sent_on'], 'scheduled_reminders_once_a_day');
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('scheduled_reminders');
    }
};
