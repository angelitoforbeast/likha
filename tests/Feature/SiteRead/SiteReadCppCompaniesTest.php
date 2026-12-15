<?php

namespace Tests\Feature\SiteRead;

use App\Http\Controllers\CPPController;
use App\Services\SiteRead\CppRead;
use App\Support\Company;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Company\S378\SecondCompany;

require_once __DIR__ . '/../Company/378/SecondCompany.php';

/**
 * Spec 388 S-388.A.1 and A.2: the Incepxion server with Likha as its second company (spec 378). A read signed for
 * Likha's host answers Likha's CPP table only, with the numbers of CPPController's own matrix for Likha; Incepxion's
 * host answers Incepxion's only. Shop L (Page 1001) is Likha's, Shop I (Page 2001) Incepxion's; each has rows on the
 * same days, and the other company's name never appears in the answer.
 */
class SiteReadCppCompaniesTest extends SiteReadTestCase
{
    use CppRows;
    use SecondCompany;

    private const RANGE = 'from=2026-12-01&to=2026-12-05';

    private ?string $host = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cppTables();
        $this->onSite('incepxion');
        $this->likhaOnIncepxion();
        \Illuminate\Support\Facades\DB::table('app_settings')->insert(['key' => 'company.likha.site_read.actors', 'value' => 'forbeast:42', 'created_at' => now(), 'updated_at' => now()]);
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
        foreach (['Shop L' => [120, 'Tripod', '499'], 'Shop I' => [300, 'Lamp', '350']] as $page => [$php, $item, $cod]) {
            $this->spend($page, '2026-12-01', $php, 12, 2400);
            $this->sale($page, '2026-12-01', 'PROCEED', $item, $cod);
            $this->sale($page, '2026-12-01', 'CANNOT PROCEED', $item, $cod);
            $this->spend($page, '2026-12-03', $php / 2, 3, 900);
            $this->sale($page, '2026-12-03', 'PROCEED', $item, $cod);
        }
    }

    protected function send(string $method, string $uri, array $headers = [], string $content = '', array $server = []): TestResponse
    {
        $request = Request::create(($this->host ?? self::HOSTS[$this->site]) . $uri, $method, [], [], [], $server, $content);
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    /** CPPController's own matrix for $co and the range, summed as the page sums it. */
    private function expected(string $co, string $from, string $to): array
    {
        $matrix = Company::as($co, fn () => (new \ReflectionMethod(CPPController::class, 'buildData'))->invoke(app(CPPController::class), $from, $to)[0]);

        return json_decode(json_encode(['from' => $from, 'to' => $to, 'item' => null] + CppRead::table($matrix, $from, $to, null)), true);
    }

    public function test_S_388_A_1_likhas_host_answers_likhas_table_only_with_the_cpp_pages_numbers(): void
    {
        $this->host = 'https://likhaaitech.com';
        $r = $this->read('cpp', self::RANGE, ['secret' => self::$likhaSecret]);
        $r->assertOk();
        $j = json_decode($r->getContent(), true);

        $this->assertSame('likha', $j['site']);
        $this->assertSame(['Shop L'], array_column($j['data']['rows'], 'page'));
        $this->assertEquals($this->expected('likha', '2026-12-01', '2026-12-05'), $j['data']);
        // 180 spent; 3 orders on days with spend; CPP 60; CPI 180 / (120/50 + 60/66.67), the page's weighted CPI.
        $this->assertSame([180, 3, 60, 54], [(int) $j['data']['total']['spent'], $j['data']['total']['orders'], (int) $j['data']['total']['cpp'], (int) $j['data']['total']['cpi']]);
        $this->assertStringNotContainsString('Shop I', $r->getContent());
        $this->assertStringNotContainsString('Lamp', $r->getContent());
        $this->assertSame('incepxion', Company::current(), 'the company is restored after the read');

        // Likha's secret never reads Incepxion's table: not on Incepxion's host, not by naming it.
        $this->host = 'https://incepxion.pro';
        $this->assertError($this->read('cpp', self::RANGE, ['secret' => self::$likhaSecret]), 401, 'refused');
        $this->host = 'https://likhaaitech.com';
        $this->assertError($this->read('cpp', self::RANGE . '&company=incepxion', ['secret' => self::$likhaSecret]), 404, 'company');
    }

    public function test_S_388_A_2_incepxions_host_answers_incepxions_table_only(): void
    {
        $r = $this->read('cpp', self::RANGE);
        $r->assertOk();
        $j = json_decode($r->getContent(), true);

        $this->assertSame('incepxion', $j['site']);
        $this->assertSame(['Shop I'], array_column($j['data']['rows'], 'page'));
        $this->assertEquals($this->expected('incepxion', '2026-12-01', '2026-12-05'), $j['data']);
        $this->assertSame(450, (int) $j['data']['total']['spent']);
        $this->assertStringNotContainsString('Shop L', $r->getContent());
        $this->assertStringNotContainsString('Tripod', $r->getContent());
    }

    public function test_S_388_A_1_with_the_368d_side_table_each_order_counts_for_the_company_of_its_row(): void
    {
        // Spec 368d: an order with a macro_output_pages row belongs to that row's company, whatever its page name; the
        // read reads the two scope parts (orders with a row, orders without) and adds them up, as the page counts them.
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => 'database/migrations/2026_12_11_368320_create_macro_output_pages_table.php']);
        $this->flushOrderPagesTable();
        $ids = [];
        foreach ([['Shop I', 'likha', 'Mug'], ['Shop L', 'incepxion', 'Fan'], ['Shop L', 'likha', 'Tripod'], ['Shop L', null, 'Tripod']] as [$page, $co, $item]) {
            $this->sale($page, '2026-12-03', 'PROCEED', $item, '250');
            $id = (int) \Illuminate\Support\Facades\DB::table('macro_output')->max('id');
            if ($co !== null) \Illuminate\Support\Facades\DB::table('macro_output_pages')->insert(['macro_output_id' => $id, 'page_id' => '1', 'host_scope' => $co]);
            $ids[] = $id;
        }
        $this->assertTrue(\App\Services\OrderEncode\OrderPages::hasTable());
        $this->assertCount(2, Company::as('likha', fn () => \App\Services\OrderEncode\OrderPages::scopeParts(\App\Models\MacroOutput::query(), 'PAGE')));

        $this->host = 'https://likhaaitech.com';
        $likha = json_decode($this->read('cpp', self::RANGE, ['secret' => self::$likhaSecret])->assertOk()->getContent(), true)['data'];
        $this->host = null;
        $incepxion = json_decode($this->read('cpp', self::RANGE)->assertOk()->getContent(), true)['data'];

        $this->assertEquals($this->expected('likha', '2026-12-01', '2026-12-05'), $likha);
        $this->assertEquals($this->expected('incepxion', '2026-12-01', '2026-12-05'), $incepxion);
        // Likha: Shop L's 3 orders and its two new ones (its own row, and no row); the order of Shop L moved to Incepxion is
        // not Likha's. The order of Shop I moved to Likha is a Likha "Shop I" cell, without spend, so it is not a row (as on
        // the page), and the moved Shop L order is likewise no Incepxion row.
        $this->assertSame(['Shop L'], array_column($likha['rows'], 'page'), 'Shop I has no Likha spend, so no Likha row');
        $this->assertSame(5, $likha['total']['orders']);
        $this->assertSame(3, $incepxion['total']['orders']);
        $cells = Company::as('likha', fn () => CppRead::matrix('2026-12-03', '2026-12-03', fn ($q, $cap) => $q->get()->all()));
        $this->assertSame([['i' => 'Mug', 'c' => '250', 'n' => 1]], $cells['Shop I']['2026-12-03']['item_pairs']);
    }

    private function flushOrderPagesTable(): void
    {
        $p = new \ReflectionProperty(\App\Services\OrderEncode\OrderPages::class, 'tables');
        $p->setValue(null, null);
    }

    public function test_S_388_A_4_a_page_list_of_the_other_company_is_refused_never_read(): void
    {
        $this->actors('forbeast:*');
        \Illuminate\Support\Facades\DB::table('app_settings')->where('key', 'company.likha.site_read.actors')->update(['value' => 'forbeast:*']);

        // Incepxion's host with Likha's Page: 404 company (368d B7), as for Replies.
        $this->assertError($this->read('cpp', self::RANGE . '&pages=1001'), 404, 'company');
        $this->host = 'https://likhaaitech.com';
        $this->assertError($this->read('cpp', self::RANGE . '&pages=2001', ['secret' => self::$likhaSecret]), 404, 'company');
        $this->assertSame(['Shop L'], array_column(json_decode($this->read('cpp', self::RANGE . '&pages=1001', ['secret' => self::$likhaSecret])->getContent(), true)['data']['rows'], 'page'));
    }
}
