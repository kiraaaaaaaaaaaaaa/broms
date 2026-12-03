<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WorkflowTemplate::$fillable includes `module`, but the column was never
 * created. Add it as a nullable string so mass assignment persists it.
 */
return new class extends Migration
{
    /**
     * Add the indexed module column when the table exists and lacks it.
     */
    public function up(): void
    {
        if (Schema::hasTable('workflow_templates') && ! Schema::hasColumn('workflow_templates', 'module')) {
            Schema::table('workflow_templates', function (Blueprint $table) {
                $table->string('module', 100)->nullable()->after('name')->index();
            });
        }
    }

    /**
     * Drop the index and the column if present.
     */
    public function down(): void
    {
        if (Schema::hasTable('workflow_templates') && Schema::hasColumn('workflow_templates', 'module')) {
            Schema::table('workflow_templates', function (Blueprint $table) {
                $table->dropIndex(['module']);
                $table->dropColumn('module');
            });
        }
    }
};
