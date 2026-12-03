<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permission abilities granted to roles through permission_role. module is the
 * feature area a permission belongs to; the role management page sorts by it.
 */
return new class extends Migration
{
    /**
     * Create the permissions table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $table) {
                $table->id();
                // Dotted ability key, e.g. "user-management.view".
                $table->string('name', 150)->unique();
                $table->string('module', 100)->nullable()->index();
                $table->text('description')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Drop the permissions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
