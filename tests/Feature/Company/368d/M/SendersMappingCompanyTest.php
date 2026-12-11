<?php

namespace Tests\Feature\Company\S368d\M;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d merge (amendment C1 asks it of Company.php): with two companies a J&T sender-name mapping is its own
 * company's (`host_scope`, NULL = the server's own; spec 368e item 4: whatever its page, as a J&T row with no stamp).
 * So a channel name saved by a company (no company row: TELE, RID, …) follows the company that saved it.
 */
class SendersMappingCompanyTest extends JntCompanyTestCase
{
    private function mapping(string $page, string $sender, ?string $host): void
    {
        DB::table('page_sender_mappings')->insert(['PAGE' => $page, 'SENDER_NAME' => $sender, 'host_scope' => $host,
            'created_at' => now(), 'updated_at' => now()]);
        Company::flush();
    }

    public function test_368d_m_two_companies_a_mapping_is_its_own_company_s(): void
    {
        $this->twoCompanies(); // Shop L (likha, its mapping NULL), Shop I and Shop I2 (incepxion, Sender I stamped)
        $this->mapping('TELE', 'Tele Sender I', 'incepxion');    // a channel of incepxion's, saved by it
        $this->mapping('TELE', 'Tele Sender L', null);           // the same channel name, the server's own
        $this->mapping('Shop I2', 'Moved Sender', null);         // no stamp: the server's own (spec 368e item 4; 372 stamps moved rows)

        $this->assertEqualsCanonicalizing(['sender i', 'tele sender i'], Company::senders('incepxion'));
        $this->assertEqualsCanonicalizing(['sender l', 'tele sender l', 'moved sender'], Company::senders('likha'));
        $this->assertEqualsCanonicalizing(['sender i', 'tele sender i'], Company::foreignSenders('likha'));

        $this->jnt('Tele Sender I', ['waybill_number' => 'WBT1']);
        $this->jnt('Tele Sender L', ['waybill_number' => 'WBT2']);
        $wb = fn (string $co) => Company::scope(DB::table('from_jnts'), 'sender', $co, 'sender')->orderBy('waybill_number')->pluck('waybill_number')->all();
        $this->assertSame(['WBT1'], $wb('incepxion'));
        $this->assertSame(['WBT2'], $wb('likha'));
    }

    public function test_368d_m_one_company_keeps_the_page_rule(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->mapping('TELE', 'Tele Sender', null);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame([], Company::senders('incepxion'));
        $this->assertSame([], Company::foreignSenders('likha'));
        $this->assertSame([], DB::getQueryLog(), 'one company: no mapping read');
        DB::disableQueryLog();
    }
}
