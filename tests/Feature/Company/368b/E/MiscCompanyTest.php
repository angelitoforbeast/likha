<?php

namespace Tests\Feature\Company\SliceE;

require_once __DIR__ . '/SliceETestCase.php';

use App\Services\CardStatement\CardReconcile;
use App\Services\NavBadgeService;
use App\Services\NightAstraRun;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Spec 368b slice E: night Astra orders, card statement Meta records and nav badges per company. */
class MiscCompanyTest extends SliceETestCase
{
    private const DAY = '2026-12-01';

    protected function moreTables(): void
    {
        Schema::table('macro_output', fn (Blueprint $t) => $t->string('APP SCRIPT CHECKER')->nullable());
        Schema::create('payment_activity_ads_manager', function (Blueprint $t) {
            $t->id();
            $t->date('date')->nullable();
            $t->string('transaction_id')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
            $t->string('ad_account')->nullable();
            $t->string('payment_method')->nullable();
            $t->string('host_scope', 20)->nullable();   // spec 368 (migration 368100)
        });
        Schema::create('page_sender_mappings', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->string('SENDER_NAME')->nullable();
            $t->string('item_name')->nullable();
            $t->string('host_scope', 20)->nullable();   // spec 368d amendment C1 (migration 368550)
        });
    }

    private function seedOrders(): void
    {
        foreach (['Shop L', 'Shop I', 'Shop I2'] as $page) {
            DB::table('macro_output')->insert(['PAGE' => $page, 'ITEM_NAME' => 'SOAP', 'STATUS' => null, 'ts_date' => self::DAY]);
        }
    }

    private function freshBadges(): array
    {
        (fn () => self::$cache = null)->bindTo(null, NavBadgeService::class)();

        return NavBadgeService::counts();
    }

    public function test_S_368b_1_night_astra_picks_the_companys_own_orders(): void
    {
        $this->twoCompanies();
        $this->seedOrders();

        $pages = fn (string $co) => $this->as($co, fn () => (new NightAstraRun())->selection(self::DAY)->pluck('PAGE')->all());

        $this->assertSame(['Shop L'], $pages('likha'));
        $this->assertEqualsCanonicalizing(['Shop I', 'Shop I2'], $pages('incepxion'));
    }

    public function test_S_368b_1_card_statement_reads_the_companys_meta_records(): void
    {
        $this->twoCompanies();
        DB::table('payment_activity_ads_manager')->insert([
            ['date' => self::DAY, 'transaction_id' => 't1', 'amount' => 10, 'payment_method' => 'Visa 1111', 'host_scope' => null],
            ['date' => self::DAY, 'transaction_id' => 't2', 'amount' => 20, 'payment_method' => 'Visa 2222', 'host_scope' => 'incepxion'],
        ]);
        $cards = fn (string $co) => $this->as($co, fn () => app(CardReconcile::class)->cards());
        $meta  = fn (string $co) => $this->as($co, fn () => array_column(app(CardReconcile::class)->meta([self::DAY, self::DAY]), 'transaction_id'));

        $this->assertSame(['Visa 1111'], $cards('likha'));
        $this->assertSame(['Visa 2222'], $cards('incepxion'));
        $this->assertSame(['t1'], $meta('likha'));
        $this->assertSame(['t2'], $meta('incepxion'));
    }

    public function test_S_368b_1_nav_badges_count_the_companys_unmapped_pages(): void
    {
        $this->twoCompanies();
        $this->seedOrders();

        $this->assertSame(1, $this->as('likha', fn () => $this->freshBadges()['jnt_sender_name'] ?? 0));
        $this->assertSame(2, $this->as('incepxion', fn () => $this->freshBadges()['jnt_sender_name'] ?? 0));
    }

    public function test_S_368b_4_one_company_keeps_the_raw_sql(): void
    {
        $this->seedOrders();
        DB::table('payment_activity_ads_manager')->insert(['date' => self::DAY, 'transaction_id' => 't1', 'amount' => 10, 'payment_method' => 'Visa 1111']);

        $sql = implode("\n", array_merge(
            $this->sqlOf(fn () => (new NightAstraRun())->selection(self::DAY)->get()),
            $this->sqlOf(fn () => app(CardReconcile::class)->cards()),
            $this->sqlOf(fn () => $this->freshBadges()),
        ));

        $this->assertStringNotContainsStringIgnoringCase('not in', $sql);
        $this->assertStringNotContainsString('host_scope', $sql);
        $this->assertSame(['Shop L', 'Shop I', 'Shop I2'], (new NightAstraRun())->selection(self::DAY)->pluck('PAGE')->all());
    }
}
