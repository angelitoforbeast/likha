<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 379: no reversible copy of a password is kept. Sets every users.password_plain to NULL, in batches of BATCH
 * existing ids (keyset by id, so a moved company's far-off ids cost no empty passes), with a short pause between
 * batches. Touches no other column (not updated_at). Safe to run again. The column stays; it is dropped in a later
 * release.
 *
 * Irreversible: down() restores nothing. Database backups taken before this runs still hold the copies until they
 * expire.
 *
 * Dry run (read-only) of the rows it changes:
 *   SELECT COUNT(*) AS copies, MIN(id) AS first_id, MAX(id) AS last_id FROM users WHERE password_plain IS NOT NULL;
 */
return new class extends Migration
{
    private const BATCH = 5000;
    private const PAUSE_MICROSECONDS = 200000;

    public function up(): void
    {
        if (!Schema::hasTable('users') || !Schema::hasColumn('users', 'password_plain')) return;
        $last = 0;
        $first = true;
        while (true) {
            $ids = DB::table('users')->where('id', '>', $last)->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
            if ($ids === []) break;
            if (!$first) usleep(self::PAUSE_MICROSECONDS);
            $first = false;
            $lo = (int) $ids[0];
            $hi = (int) $ids[count($ids) - 1];
            // At most BATCH rows: the ids between $lo and $hi are exactly this batch.
            DB::table('users')->whereBetween('id', [$lo, $hi])->whereNotNull('password_plain')->update(['password_plain' => null]);
            $last = $hi;
        }
    }

    public function down(): void
    {
        // Nothing to restore: the copies are gone for good.
    }
};
