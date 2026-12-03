<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * acting_by on task comments (the task page's Comments tab): the
 * administrator who wrote the comment while acting as the row's user
 * ("Act as", App\Services\Impersonation). Null for comments people write in
 * their own account. Set by App\Models\Concerns\RecordsActingBy.
 */
return new class extends Migration
{
    /**
     * Add the nullable acting_by foreign key when the table exists and lacks it.
     */
    public function up(): void
    {
        if (! Schema::hasTable('task_comments') || Schema::hasColumn('task_comments', 'acting_by')) {
            return;
        }

        Schema::table('task_comments', function (Blueprint $table) {
            $table->foreignId('acting_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Drop acting_by if present.
     */
    public function down(): void
    {
        if (! Schema::hasTable('task_comments') || ! Schema::hasColumn('task_comments', 'acting_by')) {
            return;
        }

        Schema::table('task_comments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acting_by');
        });
    }
};
