<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 444: the minutes kept free after a service (cleaning the chair), per service, on the service row like its
 * duration and price. 0 = none (every existing service). A small table: a plain `migrate`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('booking_services') && !Schema::hasColumn('booking_services', 'buffer_min')) {
            Schema::table('booking_services', function (Blueprint $t) {
                $t->unsignedSmallInteger('buffer_min')->default(0)->after('duration_min');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('booking_services') && Schema::hasColumn('booking_services', 'buffer_min')) {
            Schema::table('booking_services', fn (Blueprint $t) => $t->dropColumn('buffer_min'));
        }
    }
};
