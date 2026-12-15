<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 388: the two tables the CPP table reads (sqlite in memory) and made-up rows for them. Only the columns
 * CPPController::buildData reads, plus a customer column with a marker that must never leave the site.
 */
trait CppRows
{
    protected function cppTables(): void
    {
        if (!Schema::hasTable('macro_output')) {
            Schema::create('macro_output', function (Blueprint $t) {
                $t->id();
                $t->string('PAGE')->nullable();
                $t->string('ITEM_NAME')->nullable();
                $t->string('COD')->nullable();
                $t->date('ts_date')->nullable();
            });
        }
        Schema::table('macro_output', function (Blueprint $t) {
            foreach (['TIMESTAMP', 'STATUS', 'botcake_ad_id', 'CUSTOMER_NAME'] as $c) if (!Schema::hasColumn('macro_output', $c)) $t->string($c)->nullable();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name');
            $t->string('campaign_id')->nullable();
            $t->string('ad_set_id')->nullable();
            $t->string('ad_id')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->bigInteger('messaging_conversations_started')->nullable();
            $t->bigInteger('impressions')->nullable();
            $t->timestamps();
        });
    }

    protected function spend(string $page, string $day, float $php, int $msgs = 10, int $imps = 1000, string $ad = 'ad1'): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => $php,
            'messaging_conversations_started' => $msgs, 'impressions' => $imps, 'created_at' => $day . ' 08:00:00', 'updated_at' => $day . ' 21:00:00']);
    }

    protected function sale(string $page, string $day, string $status = 'PROCEED', string $item = 'Tripod', string $cod = '499', string $time = '10:00'): void
    {
        DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => $time . ' ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day,
            'STATUS' => $status, 'ITEM_NAME' => $item, 'COD' => $cod, 'CUSTOMER_NAME' => 'CUSTOMER-MARKER-388']);
    }
}
