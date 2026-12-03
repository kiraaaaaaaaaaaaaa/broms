<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organizational units, shown as "Sections" in Organization management: the
 * lowest level of the hierarchy. A unit may belong to a division and may nest
 * under a parent unit (parent_id).
 */
return new class extends Migration
{
    /**
     * Create the organizational_units table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('organizational_units')) {
            Schema::create('organizational_units', function (Blueprint $table) {
                $table->id();

                // Self-referencing hierarchy (parent unit). Safe in the same
                // CREATE because the referenced table is this one.
                $table->foreignId('parent_id')
                    ->nullable()
                    ->constrained('organizational_units')
                    ->nullOnDelete();

                $table->foreignId('division_id')
                    ->nullable()
                    ->constrained('divisions')
                    ->nullOnDelete();

                $table->string('name', 180);
                $table->string('unit_type', 80)->nullable();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->index('name');
            });
        }
    }

    /**
     * Drop the organizational_units table.
     */
    public function down(): void
    {
        Schema::dropIfExists('organizational_units');
    }
};
