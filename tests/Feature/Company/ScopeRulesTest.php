<?php

namespace Tests\Feature\Company;

use App\Services\DailyPrimaryItemService;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 368c, Company::scope: #1 (rows with no page stay the default company's), #2 (page names match whatever their case
 * and surrounding spaces), D9 (two active companies: rows with no owner belong to no company) and one function for the
 * page keys (Company::sqlKey, used by DailyPrimaryItemService::scopeKeys).
 */
class ScopeRulesTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('scope_rows', function (Blueprint $t) {
            $t->id();
            $t->string('page')->nullable();
            $t->string('page_id')->nullable();
            $t->string('sender')->nullable();
            $t->string('page_key')->nullable();
        });
    }

    private function rows(array $values, string $column): void
    {
        foreach ($values as $v) DB::table('scope_rows')->insert([$column => $v]);
    }

    private function seen(string $co, string $column, string $kind): array
    {
        return Company::scope(DB::table('scope_rows'), $column, $co, $kind)->orderBy('id')->pluck($column)->all();
    }

    public static function spellings(): array
    {
        return ['as written' => ['Shop I'], 'lower case' => ['shop i'], 'upper case' => ['SHOP I'], 'leading space' => [' Shop I'],
            'trailing spaces' => ['Shop I  '], 'both' => ['  shop I ']];
    }

    #[DataProvider('spellings')]
    public function test_2_a_page_spelled_differently_is_still_its_company_s(string $spelling): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->rows([$spelling, 'Shop L'], 'page');

        $this->assertSame([$spelling], $this->seen('incepxion', 'page', 'name'), 'incepxion sees its page');
        $this->assertSame(['Shop L'], $this->seen('likha', 'page', 'name'), 'likha does not');

        ActiveCompanies::onlyDefault(); // the rows of an inactive company stay filtered too (single() is false)
        $this->assertSame(['Shop L'], $this->seen('likha', 'page', 'name'));
    }

    public function test_2_a_sender_spelled_differently_is_still_its_company_s(): void
    {
        $this->twoCompanies();
        // Spec 368e item 4: a mapping is the company that saved it (an unstamped row is the server's).
        DB::table('page_sender_mappings')->insert([['PAGE' => 'Shop L', 'SENDER_NAME' => 'Sender L', 'host_scope' => null], ['PAGE' => 'Shop I', 'SENDER_NAME' => 'Sender I', 'host_scope' => 'incepxion']]);
        Company::flush();
        $this->rows(['Sender I', ' SENDER i ', 'Sender L'], 'sender');

        $this->assertSame(['Sender I', ' SENDER i '], $this->seen('incepxion', 'sender', 'sender'));
        $this->assertSame(['Sender L'], $this->seen('likha', 'sender', 'sender'));
    }

    public function test_1_rows_with_no_page_stay_the_default_company_s_with_one_or_two_active(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->pageId('Shop L', '1001');
        $this->pageId('Shop I', '2001');
        \App\Models\BotcakeChat::forgetPageMap();
        $this->rows([null, '', 'Shop L', 'Shop I'], 'page');
        DB::table('scope_rows')->whereIn('page', ['Shop L', 'Shop I'])->update(['page_id' => DB::raw("CASE page WHEN 'Shop L' THEN '1001' ELSE '2001' END")]);
        DB::table('scope_rows')->where('id', 2)->update(['page_id' => '']);

        foreach (['two active' => fn () => null, 'one active' => fn () => ActiveCompanies::onlyDefault()] as $case => $set) {
            $set();
            $this->assertSame([1, 2, 3], Company::scope(DB::table('scope_rows'), 'page', 'likha')->orderBy('id')->pluck('id')->all(), $case . ': name');
            $this->assertSame([1, 2, 3], Company::scope(DB::table('scope_rows'), 'page_id', 'likha', 'id')->orderBy('id')->pluck('id')->all(), $case . ': id');
            $this->assertSame([4], Company::scope(DB::table('scope_rows'), 'page', 'incepxion')->pluck('id')->all(), $case . ': never another company\'s');
            $this->assertSame([4], Company::scope(DB::table('scope_rows'), 'page_id', 'incepxion', 'id')->pluck('id')->all());
        }
    }

    public function test_D9_two_active_companies_a_row_of_an_unmapped_page_belongs_to_no_company(): void
    {
        $this->twoCompanies();
        $this->rows(['Shop L', 'Shop I', 'Unmapped Page', '_all', '_all@incepxion'], 'page');

        $this->assertSame(['Shop L', '_all'], $this->seen('likha', 'page', 'name'), 'the default company: its pages and its "all pages" row');
        $this->assertSame(['Shop I', '_all@incepxion'], $this->seen('incepxion', 'page', 'name'));

        ActiveCompanies::onlyDefault();
        $this->assertSame(['Shop L', 'Unmapped Page', '_all'], $this->seen('likha', 'page', 'name'), 'one active company: as before');
    }

    public function test_D9_a_sender_with_no_mapping_belongs_to_no_company(): void
    {
        $this->twoCompanies();
        // Spec 368e item 4: a mapping is the company that saved it (an unstamped row is the server's).
        DB::table('page_sender_mappings')->insert([['PAGE' => 'Shop L', 'SENDER_NAME' => 'Sender L', 'host_scope' => null], ['PAGE' => 'Shop I', 'SENDER_NAME' => 'Sender I', 'host_scope' => 'incepxion']]);
        Company::flush();
        $this->rows(['Sender L', 'Sender I', 'Nobody', null], 'sender');

        $this->assertSame(['Sender L', null], $this->seen('likha', 'sender', 'sender'));
        $this->assertSame(['Sender I'], $this->seen('incepxion', 'sender', 'sender'));
    }

    public function test_page_keys_use_one_function_in_php_and_sql(): void
    {
        $this->assertSame('café  ñino', Company::sqlKey('  CAFÉ  Ñino '), 'only spaces trimmed, inner spaces kept, every letter lower case');
        $this->assertSame("\tpage", Company::sqlKey("\tPage "), 'SQL TRIM trims spaces only');

        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Café Ñ', 'incepxion');
        $this->rows([Company::sqlKey('Shop L'), Company::sqlKey('Café Ñ'), 'other'], 'page_key');

        $keys = fn (string $co) => DailyPrimaryItemService::scopeKeys(DB::table('scope_rows'), 'page_key', $co)->orderBy('id')->pluck('page_key')->all();
        $this->assertSame(['café ñ'], $keys('incepxion'));
        $this->assertSame(['shop l'], $keys('likha'), 'two active companies: the unmapped key is no company\'s');
    }

    public function test_one_company_scope_adds_no_sql_for_any_kind(): void
    {
        $this->pageOf('Shop L', 'likha');
        foreach (['name' => 'page', 'id' => 'page_id', 'sender' => 'sender', 'key' => 'page_key'] as $kind => $col) {
            $plain = DB::table('scope_rows')->where('id', '>', 0);
            $scoped = Company::scope(DB::table('scope_rows')->where('id', '>', 0), $col, null, $kind);
            $this->assertSame($plain->toSql(), $scoped->toSql(), $kind);
            $this->assertSame($plain->getBindings(), $scoped->getBindings(), $kind);
        }
        $this->assertSame(DB::table('scope_rows')->toSql(), DailyPrimaryItemService::scopeKeys(DB::table('scope_rows'), 'page_key')->toSql());
    }
}
