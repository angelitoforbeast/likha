<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 444: a blocked time (lunch, leave) is an appointments row with no service, so service_id may be NULL; and the
 * time a pending Messenger booking holds its time until (hold_until, read every minute by bookings:remind, hence a
 * column with an index). Existing rows keep their values (hold_until NULL: no expiry for bookings made before this).
 * The table is small: a plain `migrate`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('appointments')) return;
        Schema::table('appointments', function (Blueprint $t) {
            $t->unsignedBigInteger('service_id')->nullable()->change();
        });
        if (!Schema::hasColumn('appointments', 'hold_until')) {
            Schema::table('appointments', function (Blueprint $t) {
                $t->dateTime('hold_until')->nullable()->after('slot_hold');
                $t->index('hold_until', 'appointments_hold_until_idx');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('appointments')) return;
        if (Schema::hasColumn('appointments', 'hold_until')) {
            Schema::table('appointments', function (Blueprint $t) {
                $t->dropIndex('appointments_hold_until_idx');
                $t->dropColumn('hold_until');
            });
        }
    }
};
