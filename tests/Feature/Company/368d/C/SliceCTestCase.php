<?php

namespace Tests\Feature\Company\Slice368dC;

require_once dirname(__DIR__, 2) . '/368b/D/JntCompanyTestCase.php';

use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice C (orders and J&T): the 368b slice D database (every migration that runs on sqlite, so the side table
 * macro_output_pages too), the server's company likha. twoCompanies(): Shop L is likha's page, Shop I and Shop I2
 * incepxion's, both companies active. Without it the server has one company.
 */
abstract class SliceCTestCase extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OrderPages::flush();
    }

    /** The order's macro_output_pages row (as OrderPages::record writes it): $co NULL-stored for the server's company. */
    protected function stamp(int $orderId, string $co, ?string $pageId = null): void
    {
        DB::table(OrderPages::TABLE)->insert(['macro_output_id' => $orderId, 'page_id' => $pageId,
            'host_scope' => Company::hostValue($co), 'created_at' => now()]);
    }

    /** The SQL statements $work sends. */
    protected function sqlOf(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        return array_map(fn ($q) => $q['query'], DB::getQueryLog());
    }

    /**
     * One company "changes nothing": in the statements of this slice's tables (orders, J&T, fee settings, macro imports)
     * no company column, no side table, no page list. The request's other statements (navigation, sign-in, settings
     * reads) are not this slice's and are left out.
     */
    protected function assertTodaysSql(array $sql, string $family): void
    {
        $sql = array_values(array_filter($sql, fn ($s) => preg_match('/macro_output|macro_import|jnt_|from_jnts|fee_settings/', $s)));
        $this->assertNotSame([], $sql, $family);
        $text = implode("\n", $sql);
        $this->assertStringNotContainsString('host_scope', $text, $family);
        $this->assertStringNotContainsString(OrderPages::TABLE, $text, $family);
        $this->assertStringNotContainsStringIgnoringCase(' not in ', $text, $family);
        $this->assertStringNotContainsString('1 = 0', $text, $family);
    }
}
