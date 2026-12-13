<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 372: roles.access_level, which the Roles screen (RoleController store/update, roles/index) reads and writes.
 * It came from two migrations of 2025-07-06 (add_access_level_to_roles_table) that ran on Likha and were deleted from
 * the code two days later (9bdf91c4), so a database built after that (Incepxion) has no such column and the move's
 * --plan refuses roles. Nullable, as the screen saves an empty field as NULL. Rerun-safe: nothing when it is there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('roles') || Schema::hasColumn('roles', 'access_level')) return;
        Schema::table('roles', function (Blueprint $table) {
            $table->integer('access_level')->nullable()->default(1);
        });
    }

    public function down(): void
    {
        // Not dropped: on Likha the column (and its values) predates this migration.
    }
};
