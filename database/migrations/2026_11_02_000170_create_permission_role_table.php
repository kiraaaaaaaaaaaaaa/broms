<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pivot that grants permissions to roles (many-to-many). A row is removed when
 * either its permission or its role is deleted.
 */
return new class extends Migration
{
    /**
     * Create the permission_role pivot unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permission_role')) {
            Schema::create('permission_role', function (Blueprint $table) {
                $table->foreignId('permission_id')
                    ->constrained('permissions')
                    ->cascadeOnDelete();
                $table->foreignId('role_id')
                    ->constrained('roles')
                    ->cascadeOnDelete();

                // sync()/syncWithoutDetaching() are called without
                // withTimestamps(), so default in the DB.
                $table->timestamp('created_at')->nullable()->useCurrent();
                $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();

                $table->primary(['permission_id', 'role_id']);
                $table->index('role_id');
            });
        }
    }

    /**
     * Drop the permission_role pivot, removing every permission grant.
     */
    public function down(): void
    {
        Schema::dropIfExists('permission_role');
    }
};
