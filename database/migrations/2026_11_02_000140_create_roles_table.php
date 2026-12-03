<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access roles, linked to users through role_user and to permissions through
 * permission_role. is_system marks built-in roles, which
 * RoleManagementController refuses to delete.
 */
return new class extends Migration
{
    /**
     * Create the roles table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->id();
                // Looked up by name, e.g. "Super Administrator", "Staff".
                $table->string('name', 100)->unique();
                $table->text('description')->nullable();
                $table->boolean('is_system')->default(false)->index();
                $table->timestamps();
            });
        }
    }

    /**
     * Drop the roles table.
     */
    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
