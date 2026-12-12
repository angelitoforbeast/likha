<?php

namespace Tests\Feature\Company\S368h;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368h item 7 (368g G4): company:tag-own --from-id checks the names it would tag against other companies' orders
 * whenever an order has another company's macro_output_pages row, also when no page or user row names that company yet
 * (order rows moved in first). The server's company is likha; one company active, no incepxion page or user row.
 */
class TagOwnOrderRowsTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CompanyOwnTags::$pauseMs = 0;
        Company::flush();
    }

    protected function tearDown(): void
    {
        CompanyOwnTags::$pauseMs = 200;
        parent::tearDown();
    }

    private function order(string $page, ?string $co = null): int
    {
        $id = $this->macro($page);
        if ($co !== null) $this->stamp($id, $co);

        return $id;
    }

    public function test_h7_from_id_skips_a_name_an_earlier_order_row_of_another_company_uses_with_no_page_or_user_row(): void
    {
        $first = $this->order('TELE 1', 'incepxion'); // before the id the run starts after
        $this->order('TELE 1');
        $this->order('MANUAL 2');
        $this->assertSame([], Company::foreignPages('likha'));
        $this->assertSame([], Company::otherUsers('likha'));

        $code = Artisan::call('company:tag-own', ['--from-id' => $first]);
        $out = Artisan::output();
        Company::flush();

        $this->assertSame(0, $code, $out);
        $this->assertNull(Company::tagOf('TELE 1'), $out);
        $this->assertSame('likha', Company::tagOf('MANUAL 2'));
        $this->assertStringContainsString("Skipped 1 order page name(s) that another company's orders use: TELE 1", $out);
    }

    public function test_h7_from_id_with_only_server_company_rows_tags_as_before(): void
    {
        $first = $this->order('TELE 1');
        DB::table('macro_output_pages')->insert(['macro_output_id' => $this->order('TELE 1'), 'page_id' => null, 'host_scope' => null, 'created_at' => now()]);
        $this->order('TELE 1');

        $code = Artisan::call('company:tag-own', ['--from-id' => $first]);
        Company::flush();

        $this->assertSame(0, $code);
        $this->assertSame('likha', Company::tagOf('TELE 1'));
    }
}
