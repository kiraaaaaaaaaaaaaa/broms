<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task creation flow (plan Step 15): a task is either a General task (office
 * or admin work, no PAP or activity) or a PAP-based task.
 *
 *   tasks.kind    general | pap   (existing rows are PAP-based)
 *   tasks.pap_id  now nullable    (null for General tasks)
 */
return new class extends Migration
{
    /**
     * Add kind, make pap_id nullable, then backfill kind from pap_id.
     */
    public function up(): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }

        if (! Schema::hasColumn('tasks', 'kind')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->string('kind', 10)->default('pap')->after('task_type_id')->index();
            });
        }

        Schema::table('tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('pap_id')->nullable()->change();
        });

        // Backfill: every existing task with a PAP is PAP-based; a row that
        // somehow has none is General.
        DB::table('tasks')->whereNotNull('pap_id')->update(['kind' => 'pap']);
        DB::table('tasks')->whereNull('pap_id')->update(['kind' => 'general']);
    }

    /**
     * Drop kind; pap_id is left nullable (see the note inside).
     */
    public function down(): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }

        if (Schema::hasColumn('tasks', 'kind')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->dropIndex(['kind']);
                $table->dropColumn('kind');
            });
        }

        // pap_id stays nullable on rollback: General tasks have no PAP to
        // put back, and forcing NOT NULL would fail on those rows.
    }
};
