<?php

namespace Tests\Feature\Company\S368e\E1;

require_once dirname(__DIR__, 2) . '/368b/D/JntCompanyTestCase.php';

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368e item 4: Company::senders() and the J&T row rule (scopeHost) agree: a row with no stamp is the server
 * company's. A sender mapping with NULL host_scope is the server's whatever its page; a moved-in company's mappings are
 * stamped by the data move (372). Before, a NULL mapping on another company's page went to that page's company while
 * the J&T rows of the same sender (NULL host) stayed the server's.
 */
class SenderMappingStampTest extends JntCompanyTestCase
{
    public function test_368e_4_an_unstamped_mapping_is_the_server_company_s_as_an_unstamped_jnt_row(): void
    {
        $this->twoCompanies();
        DB::table('page_sender_mappings')->insert(['PAGE' => 'Shop I2', 'SENDER_NAME' => 'Unstamped Sender', 'host_scope' => null, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('from_jnts')->insert(['waybill_number' => 'WBU', 'sender' => 'Unstamped Sender', 'status' => 'In Transit', 'cod' => '1',
            'submission_time' => '2026-12-01 10:00:00', 'host_scope' => null, 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();

        $this->assertContains('unstamped sender', Company::senders('likha'));
        $this->assertNotContains('unstamped sender', Company::senders('incepxion'));
        $bySender = fn (string $co) => Company::scope(DB::table('from_jnts'), 'sender', $co, 'sender')->pluck('waybill_number')->all();
        $byHost = fn (string $co) => Company::scopeHost(DB::table('from_jnts'), 'host_scope', $co)->pluck('waybill_number')->all();
        $this->assertSame($byHost('likha'), $bySender('likha'));
        $this->assertSame(['WBU'], $bySender('likha'));
        $this->assertSame([], $bySender('incepxion'));
    }

    public function test_368e_4_one_company_no_mapping_read(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        DB::table('page_sender_mappings')->insert(['PAGE' => 'Shop L', 'SENDER_NAME' => 'Sender L', 'created_at' => now(), 'updated_at' => now()]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame([], Company::senders('likha'));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }
}
