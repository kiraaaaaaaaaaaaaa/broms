<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links each task to its task type. Nullable, and set to null when the
 * task type is deleted.
 */
return new class extends Migration
{
    /**
     * Add the foreign key after id; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('tasks', 'task_type_id')) {
            return;
        }

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('task_type_id')
                ->nullable()
                ->after('id')
                ->constrained('task_types')
                ->nullOnDelete();
        });
    }

    /**
     * Drop the foreign key and column if present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('tasks', 'task_type_id')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->dropConstrainedForeignId('task_type_id');
            });
        }
    }
};
