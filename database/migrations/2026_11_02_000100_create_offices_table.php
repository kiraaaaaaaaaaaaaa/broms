<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offices, shown as "Sectors" in Organization management: the top level of the
 * Sector > Division > Section hierarchy used to place users, assign workflow
 * reviewers and decide document visibility.
 */
return new class extends Migration
{
    /**
     * Create the offices table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('offices')) {
            Schema::create('offices', function (Blueprint $table) {
                $table->id();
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
     * Drop the offices table.
     */
    public function down(): void
    {
        Schema::dropIfExists('offices');
    }
};
