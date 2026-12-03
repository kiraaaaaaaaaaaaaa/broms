<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * acting_by on the audit and history tables: the administrator who did the
 * action while acting as the row's user ("Act as", App\Services\Impersonation).
 * Null for everything done by people in their own account. Set by
 * App\Models\Concerns\RecordsActingBy when the row is created.
 */
return new class extends Migration
{
    /** Audit / history tables written by the app. */
    public const TABLES = [
        'task_activity_logs',
        'task_routing_logs',
        'document_access_logs',
        'budget_audit_logs',
    ];

    /**
     * Add the nullable acting_by foreign key to each listed table that exists and lacks it.
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name) || Schema::hasColumn($name, 'acting_by')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('acting_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    /**
     * Drop acting_by from each listed table that has it.
     */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name) || ! Schema::hasColumn($name, 'acting_by')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('acting_by');
            });
        }
    }
};
