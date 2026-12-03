<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PAP status lookup. Seeded with a default lifecycle because creating a PAP
 * requires a status_id.
 */
return new class extends Migration
{
    /**
     * PAP status lookup (PapController: where('is_active', true)->orderBy('name'),
     * validation status_id => exists:pap_statuses,id; views show ->name).
     */
    public function up(): void
    {
        if (Schema::hasTable('pap_statuses')) {
            return;
        }

        Schema::create('pap_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description')->nullable();
            $table->string('color', 20)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        // Default lifecycle so a PAP can be created on a fresh database
        // (status_id is required when creating a PAP). Only runs when the
        // table was just created, because up() returns early otherwise.
        $now = now();
        $rows = [];
        foreach (['Draft', 'Approved', 'Ongoing', 'Completed', 'Cancelled'] as $i => $name) {
            $rows[] = [
                'name' => $name,
                'sort_order' => $i + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('pap_statuses')->insertOrIgnore($rows);
    }

    /**
     * Drop the table, including the seeded statuses.
     */
    public function down(): void
    {
        Schema::dropIfExists('pap_statuses');
    }
};
