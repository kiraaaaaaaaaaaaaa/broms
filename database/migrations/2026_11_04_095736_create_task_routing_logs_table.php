<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History of external task routings (task_routings): action, previous and
 * new status, remarks and extra details as JSON. user_id is null for
 * updates a liaison records through the QR page. Rows are never updated,
 * so there is only created_at.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('task_routing_logs')) Schema::create('task_routing_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_routing_id')
                ->constrained('task_routings')
                ->cascadeOnDelete();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('action', 100);

            $table->string('previous_status', 50)->nullable();
            $table->string('new_status', 50)->nullable();

            $table->text('remarks')->nullable();

            $table->json('details')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['task_routing_id', 'created_at']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_routing_logs');
    }
};