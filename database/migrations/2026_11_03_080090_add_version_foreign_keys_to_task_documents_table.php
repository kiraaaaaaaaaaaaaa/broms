<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the foreign keys from task_documents to task_document_versions that
 * could not be declared when task_documents was created.
 */
return new class extends Migration
{
    /**
     * task_documents.current_version_id / approved_version_id point at
     * task_document_versions, which is created after task_documents.
     * TaskController::destroy nulls both columns before deleting versions,
     * which is consistent with these constraints.
     */
    public function up(): void
    {
        if (! Schema::hasTable('task_documents') || ! Schema::hasTable('task_document_versions')) {
            return;
        }

        // Columns that already have a foreign key are skipped, so a re-run or
        // a hand-made constraint does not cause a duplicate-key error.
        $constrained = collect(Schema::getForeignKeys('task_documents'))
            ->flatMap(fn ($fk) => $fk['columns'])
            ->all();

        Schema::table('task_documents', function (Blueprint $table) use ($constrained) {
            foreach (['current_version_id', 'approved_version_id'] as $column) {
                if (! in_array($column, $constrained, true)) {
                    $table->foreign($column)
                        ->references('id')
                        ->on('task_document_versions')
                        ->nullOnDelete();
                }
            }
        });
    }

    /**
     * Drop the two foreign keys when present, matched by Laravel's default
     * constraint names.
     */
    public function down(): void
    {
        if (! Schema::hasTable('task_documents')) {
            return;
        }

        $names = collect(Schema::getForeignKeys('task_documents'))
            ->pluck('name')
            ->all();

        Schema::table('task_documents', function (Blueprint $table) use ($names) {
            foreach ([
                'task_documents_current_version_id_foreign',
                'task_documents_approved_version_id_foreign',
            ] as $name) {
                if (in_array($name, $names, true)) {
                    $table->dropForeign($name);
                }
            }
        });
    }
};
