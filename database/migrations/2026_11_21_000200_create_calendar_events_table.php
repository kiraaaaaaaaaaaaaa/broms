<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Office calendar entries (plan Step 18): holidays, meetings, deadlines and
 * other dates that are not PAP activities or tasks. Shown on the Calendar
 * next to activities and tasks, to everyone or to one sector or division.
 *
 * starts_at / ends_at: for an all-day entry both hold midnight of the first
 * and the last day (the last day is included); a timed entry keeps its
 * times. color is a palette key (CalendarEvent::COLORS), not a hex value,
 * so the stylesheet decides the actual colours (light and dark).
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('calendar_events')) {
            return;
        }

        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('all_day')->default(true);
            $table->string('category', 20)->default('Event');
            $table->string('color', 20)->default('blue');
            $table->string('location')->nullable();
            $table->string('visibility', 20)->default('everyone');
            $table->foreignId('office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->foreignId('division_id')->nullable()->constrained('divisions')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('starts_at');
            $table->index('ends_at');
            $table->index('visibility');
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
    }
};
