<?php

use App\Support\OrgChart\RoleList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 419 amendment 3: each role's department and rank, stored with the role in the global `roles` table (shared by
 * every company): `department` (string 40, null = none) and `rank` (unsigned small int, higher = more senior, null =
 * none). Not `access_level`: that column is a free number the Roles screen shows and saves (spec 372) and no code reads.
 *
 * Fills the 419-2 role list from RoleList::LADDER (Owner, CEO and Admin stay empty). A role is matched by name trimmed,
 * inner spaces collapsed, any case; only a row with neither value set is filled, so a value the CEO changed on
 * /roles/index is kept. Idempotent: the columns are added only when missing and a second run changes nothing. The roles
 * table is small (a few dozen rows); every update is by primary key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('roles')) return;
        if (!Schema::hasColumn('roles', 'department')) {
            Schema::table('roles', fn (Blueprint $t) => $t->string('department', 40)->nullable());
        }
        if (!Schema::hasColumn('roles', 'rank')) {
            Schema::table('roles', fn (Blueprint $t) => $t->unsignedSmallInteger('rank')->nullable());
        }

        $ladder = [];
        foreach (RoleList::LADDER as $role => [$department, $rank]) $ladder[self::key($role)] = [$department, $rank];
        foreach (DB::table('roles')->orderBy('id')->limit(1000)->get(['id', 'name', 'department', 'rank']) as $row) {
            $fill = $ladder[self::key($row->name)] ?? null;
            if ($fill === null || $row->department !== null || $row->rank !== null) continue;
            DB::table('roles')->where('id', $row->id)->update(['department' => $fill[0], 'rank' => $fill[1]]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('roles')) return;
        foreach (['department', 'rank'] as $column) {
            if (Schema::hasColumn('roles', $column)) Schema::table('roles', fn (Blueprint $t) => $t->dropColumn($column));
        }
    }

    private static function key(?string $role): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $role)) ?? '');
    }
};
