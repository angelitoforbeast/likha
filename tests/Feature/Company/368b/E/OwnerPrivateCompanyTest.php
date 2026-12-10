<?php

namespace Tests\Feature\Company\SliceE;

require_once __DIR__ . '/SliceETestCase.php';

use App\Services\AnalystRts;
use App\Services\DailyPrimaryItemService;
use App\Services\ItemSettingsLog;
use App\Services\OwnerPrivate\SummaryDays;
use App\Services\PageDayClaudeActionService;
use App\Services\RtsProjection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Spec 368b slice E: /owner/private day parts, primary items, RTS rows and the settings log per company. */
class OwnerPrivateCompanyTest extends SliceETestCase
{
    private const DAY = '2026-12-01';

    protected function moreMigrations(): array
    {
        return [
            'database/migrations/2026_04_22_120000_create_page_item_settings_table.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_10_16_000001_add_is_tie_to_daily_page_primary_item.php',
        ];
    }

    protected function moreTables(): void
    {
        Schema::table('macro_output', fn (Blueprint $t) => $t->string('COD')->nullable());
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->string('page_name')->nullable();
            $t->date('day')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
        });
    }

    private function seedOrders(): void
    {
        foreach (['Shop L' => 'SOAP', 'Shop I' => 'LOTION', 'Shop I2' => 'LOTION'] as $page => $item) {
            DB::table('macro_output')->insert(['PAGE' => $page, 'ITEM_NAME' => $item, 'STATUS' => 'PROCEED', 'COD' => '499', 'ts_date' => self::DAY]);
            DB::table('ads_manager_reports')->insert(['page_name' => $page, 'day' => self::DAY, 'amount_spent_php' => 100]);
        }
    }

    private function parts(string $co): array
    {
        return $this->as($co, fn () => (new SummaryDays())->load(['orders' => [self::DAY], 'ads' => [self::DAY]], null)['parts']);
    }

    public function test_S_368b_1_day_parts_are_the_companys_own_and_cached_per_company(): void
    {
        $this->twoCompanies();
        $this->seedOrders();
        Cache::flush();

        $likha = $this->parts('likha');
        $inc   = $this->parts('incepxion');   // after likha: a shared cache entry would answer likha's rows

        $this->assertSame(['shop l'], array_column($likha['orders'][self::DAY], 0));
        $this->assertSame(['shop l'], array_keys($likha['ads'][self::DAY]));
        $this->assertEqualsCanonicalizing(['shop i', 'shop i2'], array_column($inc['orders'][self::DAY], 0));
        $this->assertEqualsCanonicalizing(['shop i', 'shop i2'], array_keys($inc['ads'][self::DAY]));
        // likha read again from its own cache entry
        $this->assertSame(['shop l'], array_column($this->parts('likha')['orders'][self::DAY], 0));
    }

    public function test_S_368b_2_primary_item_recompute_keeps_the_other_companys_rows(): void
    {
        $this->twoCompanies();
        $this->seedOrders();

        $this->as('likha', fn () => (new DailyPrimaryItemService())->recomputeRange(self::DAY, self::DAY));
        $this->assertSame(['shop l'], DB::table('daily_page_primary_item')->pluck('page_key')->all());

        $this->as('incepxion', fn () => (new DailyPrimaryItemService())->recomputeRange(self::DAY, self::DAY));
        $this->assertEqualsCanonicalizing(['shop l', 'shop i', 'shop i2'], DB::table('daily_page_primary_item')->pluck('page_key')->all());

        $this->assertFalse($this->as('incepxion', fn () => (new PageDayClaudeActionService())->pageKeyKnown('shop l')));
        $this->assertTrue($this->as('incepxion', fn () => (new PageDayClaudeActionService())->pageKeyKnown('shop i')));
        $this->assertTrue($this->as('likha', fn () => (new PageDayClaudeActionService())->pageKeyKnown('shop l')));
    }

    public function test_S_368b_2_analyst_rts_cannot_save_another_companys_page(): void
    {
        $this->twoCompanies();
        DB::table('page_item_settings')->insert(['page_name' => 'Shop L', 'item_name' => 'SOAP', 'price' => 499, 'rts_pct' => 20, 'effective_date' => '2026-01-01']);

        $error = $this->as('incepxion', fn () => (new AnalystRts())->save('Shop L', 'SOAP', 25, 'test'));

        $this->assertSame('Walang page+item na ganito sa settings.', $error);
    }

    public function test_S_368b_1_settings_log_rows_are_the_companys_own(): void
    {
        $this->twoCompanies();
        $row = fn (string $page) => ['page_name' => $page, 'item_name' => 'SOAP', 'action' => 'update', 'effective_date' => self::DAY, 'created_at' => now()];
        DB::table('page_item_settings_log')->insert([$row(''), $row('_all@incepxion'), $row('Shop L'), $row('Shop I')]);

        $pages = fn (string $co) => $this->as($co, fn () => ItemSettingsLog::scope(DB::table('page_item_settings_log'), 'page_name')->orderBy('id')->pluck('page_name')->all());

        $this->assertSame(['', 'Shop L'], $pages('likha'));
        $this->assertSame(['_all@incepxion', 'Shop I'], $pages('incepxion'));
    }

    public function test_S_368b_4_one_company_keeps_the_raw_sql(): void
    {
        $this->seedOrders();
        Cache::flush();

        $sql = implode("\n", $this->sqlOf(fn () => $this->parts('likha')));
        $sql .= implode("\n", $this->sqlOf(fn () => (new DailyPrimaryItemService())->recomputeRange(self::DAY, self::DAY)));
        $sql .= implode("\n", $this->sqlOf(fn () => (new RtsProjection())->rows(self::DAY, self::DAY)));

        $this->assertStringNotContainsStringIgnoringCase('not in', $sql);
        $this->assertStringNotContainsString('1 = 0', $sql);
        $this->assertSame('', ItemSettingsLog::noPage());
        $this->assertSame('owner_private:day:v1:orders:' . self::DAY, (fn ($d) => self::entryKey('orders', $d))->call(new SummaryDays(), self::DAY));
    }
}
