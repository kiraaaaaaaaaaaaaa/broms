<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Divisions, the middle level of the organization hierarchy. A division may
 * belong to an office (sector); deleting the office sets office_id to null.
 */
return new class extends Migration
{
    /**
     * Create the divisions table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('divisions')) {
            Schema::create('divisions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')
                    ->nullable()
                    ->constrained('offices')
                    ->nullOnDelete();
                $table->string('name', 180);
                $table->string('code', 50)->nullable()->unique();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->index('name');
            });
        }
    }

    /**
     * Drop the divisions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('divisions');
    }
};
