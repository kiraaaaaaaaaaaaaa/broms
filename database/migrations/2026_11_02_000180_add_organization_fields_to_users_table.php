<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the organization profile to users: employee_no, links to office,
 * division, organizational unit and position, phone, and an is_active flag.
 * Each column is added only when missing, so a partly migrated users table is
 * completed instead of failing.
 */
return new class extends Migration
{
    /**
     * Foreign-keyed columns => referenced table.
     * All are nullable and set to null when the referenced row is deleted.
     */
    private array $foreignColumns = [
        'office_id' => 'offices',
        'division_id' => 'divisions',
        'organizational_unit_id' => 'organizational_units',
        'position_id' => 'positions',
    ];

    /**
     * Add each missing column; columns that already exist are left as they are.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'employee_no')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('employee_no', 80)->nullable()->unique()->after('email');
            });
        }

        foreach ($this->foreignColumns as $column => $referenced) {
            if (! Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column, $referenced) {
                    $table->foreignId($column)
                        ->nullable()
                        ->constrained($referenced)
                        ->nullOnDelete();
                });
            }
        }

        if (! Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone', 40)->nullable();
            });
        }

        if (! Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                // Default true so accounts created without an explicit
                // is_active value are active.
                $table->boolean('is_active')->default(true)->index();
            });
        }
    }

    /**
     * Drop the foreign keys and columns this migration adds, when present.
     * The is_active index is dropped before its column.
     */
    public function down(): void
    {
        foreach (array_keys($this->foreignColumns) as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropConstrainedForeignId($column);
                });
            }
        }

        if (Schema::hasColumn('users', 'employee_no')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['employee_no']);
                $table->dropColumn('employee_no');
            });
        }

        foreach (['phone', 'is_active'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    if ($column === 'is_active') {
                        $table->dropIndex(['is_active']);
                    }
                    $table->dropColumn($column);
                });
            }
        }
    }
};
