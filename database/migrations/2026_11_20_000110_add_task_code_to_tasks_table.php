<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stored task control numbers (tasks.task_code, unique). Until now the
 * number was worked out on every screen as TSK-{year created}-{id, 4 digits};
 * existing tasks get exactly that number stored, so nothing already printed
 * changes. The task counter for each year starts after the highest number
 * of that year, so new tasks continue the series (App\Services\IdGenerator).
 */
return new class extends Migration
{
    /**
     * Add the unique task_code column, store TSK-{year}-{id} on tasks that
     * have no code (500 at a time), then raise each year's task counter in
     * id_sequences to the highest task id of that year.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('tasks', 'task_code')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->string('task_code', 40)->nullable()->after('id');
                $table->unique('task_code');
            });
        }

        $highest = [];

        DB::table('tasks')
            ->select(['id', 'created_at', 'task_code'])
            ->orderBy('id')
            ->chunkById(500, function ($tasks) use (&$highest) {
                foreach ($tasks as $task) {
                    $year = $task->created_at ? Carbon::parse($task->created_at)->year : now()->year;
                    $highest[$year] = max($highest[$year] ?? 0, (int) $task->id);

                    if (filled($task->task_code)) {
                        continue;
                    }

                    DB::table('tasks')->where('id', $task->id)->update([
                        'task_code' => sprintf('TSK-%d-%04d', $year, $task->id),
                    ]);
                }
            });

        if (! Schema::hasTable('id_sequences')) {
            return;
        }

        foreach ($highest as $year => $number) {
            $existing = DB::table('id_sequences')->where('entity', 'task')->where('scope_key', (string) $year)->first();

            if ($existing) {
                DB::table('id_sequences')->where('id', $existing->id)->update([
                    'last_number' => max((int) $existing->last_number, $number),
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('id_sequences')->insert([
                    'entity' => 'task',
                    'scope_key' => (string) $year,
                    'last_number' => $number,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Drop the index and column. id_sequences counters are left as they are.
     */
    public function down(): void
    {
        if (Schema::hasColumn('tasks', 'task_code')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->dropUnique(['task_code']);
                $table->dropColumn('task_code');
            });
        }
    }
};
