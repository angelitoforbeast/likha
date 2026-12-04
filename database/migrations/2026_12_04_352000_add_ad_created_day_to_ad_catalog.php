<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 352: the day the ad was created in Ads Manager (Meta's created_time, as a Manila date), so /ads_manager/daily-output
 * lists an ad under "New" on that day even before it spends. Filled by the Meta sync (and ads:backfill-created-day);
 * null = not known yet (the page then uses first_started). One nullable column with its index; no new table.
 * Additive; down() drops the index and the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ad_catalog') || Schema::hasColumn('ad_catalog', 'ad_created_day')) {
            return;
        }
        // MySQL: the column (last, no AFTER) and its index in ONE online ALTER, so the live table's metadata lock is taken
        // once. Laravel's schema builder sends a column and an index as two ALTER statements, hence the raw statement.
        // LOCK=NONE: MySQL refuses (and changes nothing) rather than block writes.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `ad_catalog` ADD COLUMN `ad_created_day` DATE NULL, '
                .'ADD INDEX `ad_catalog_ad_created_day_index` (`ad_created_day`), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }
        Schema::table('ad_catalog', function (Blueprint $t) {
            $t->date('ad_created_day')->nullable();
            $t->index('ad_created_day', 'ad_catalog_ad_created_day_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('ad_catalog') && Schema::hasColumn('ad_catalog', 'ad_created_day')) {
            Schema::table('ad_catalog', function (Blueprint $t) {
                $t->dropIndex('ad_catalog_ad_created_day_index');
                $t->dropColumn('ad_created_day');
            });
        }
    }
};
