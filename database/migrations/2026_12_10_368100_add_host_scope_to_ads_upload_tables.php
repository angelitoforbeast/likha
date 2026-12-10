<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368: the company of the uploaded ads rows (offline_ads, payment_activity_ads_manager), so "delete all" deletes only
 * the signed-in company's rows. Nullable: NULL = the server's default company, so today's rows need no backfill and the
 * column is added without copying the table.
 */
return new class extends Migration
{
    private const TABLES = ['offline_ads', 'payment_activity_ads_manager'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table) || Schema::hasColumn($table, 'host_scope')) continue;
            Schema::table($table, fn (Blueprint $t) => $t->string('host_scope', 20)->nullable());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'host_scope')) continue;
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('host_scope'));
        }
    }
};
