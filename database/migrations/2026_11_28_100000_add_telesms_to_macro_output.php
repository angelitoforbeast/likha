<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 314: ang estado ng padala ng order sa TeleSMS, sa mismong row ng order (walang bagong table). Dalawang nullable column,
 * walang index (ang mga basa ay dumadaan muna sa index ng ts_date).
 * Malaki ang macro_output, kaya sa MySQL ay ALGORITHM=INSTANT lang (metadata, walang kopya ng table at walang lock maliban sa
 * maikling metadata lock): kapag hindi kaya ng server (hal. may FULLTEXT index ang table, o naubos ang instant row versions),
 * pumapalya ang migration sa halip na kopyahin ang table habang may order na pumapasok. Postgres 11+: ang nullable na walang
 * default ay metadata lang din; ang lock_timeout ay para hindi pumila ang mga order sa likod ng ALTER na naghihintay ng lock.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const COLUMNS = ['telesms_state', 'telesms_sent_at'];

    public function up(): void
    {
        if (!Schema::hasTable('macro_output') || Schema::hasColumn('macro_output', 'telesms_state') || Schema::hasColumn('macro_output', 'telesms_sent_at')) return;
        $driver = DB::getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement('ALTER TABLE `' . DB::getTablePrefix() . 'macro_output` ADD COLUMN `telesms_state` VARCHAR(191) NULL, ADD COLUMN `telesms_sent_at` TIMESTAMP NULL, ALGORITHM=INSTANT');

            return;
        }
        if ($driver === 'pgsql') {
            DB::statement("SET lock_timeout = '5s'");
            DB::statement('ALTER TABLE ' . DB::getTablePrefix() . 'macro_output ADD COLUMN telesms_state VARCHAR(191) NULL, ADD COLUMN telesms_sent_at TIMESTAMP(0) WITHOUT TIME ZONE NULL');
            DB::statement('SET lock_timeout = 0');

            return;
        }

        Schema::table('macro_output', function (Blueprint $t) {
            $t->string('telesms_state', 191)->nullable();
            $t->timestamp('telesms_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('macro_output')) return;
        $have = array_values(array_filter(self::COLUMNS, fn ($c) => Schema::hasColumn('macro_output', $c)));
        if (!$have) return;
        $driver = DB::getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement('ALTER TABLE `' . DB::getTablePrefix() . 'macro_output` ' . implode(', ', array_map(fn ($c) => 'DROP COLUMN `' . $c . '`', $have)) . ', ALGORITHM=INSTANT');

            return;
        }

        Schema::table('macro_output', fn (Blueprint $t) => $t->dropColumn($have));
    }
};
