<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Amendment 412-3 (b): the start times a booking's reminder was already sent for ("Y-m-d H:i", a JSON list), so a reminder
 * is never sent twice for the same start time while a moved booking still gets one for its new time. One nullable column on
 * the new appointments table (empty on a live server when this runs): a plain `migrate`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointments') && !Schema::hasColumn('appointments', 'reminded_starts')) {
            Schema::table('appointments', function (Blueprint $t) {
                $t->text('reminded_starts')->nullable()->after('reminder_sent_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('appointments') && Schema::hasColumn('appointments', 'reminded_starts')) {
            Schema::table('appointments', function (Blueprint $t) {
                $t->dropColumn('reminded_starts');
            });
        }
    }
};
