<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380 S-380.10: from_jnts, macro_output, likha_orders and ads_manager_reports hold rows of both companies with
 * different values. Every route of this spec, called as a Likha user and then as an Incepxion user, sends no statement
 * on those tables without a company predicate: host_scope, the order's macro_output_pages row, or a page predicate
 * (PAGE / page_name = or IN, or the LOWER(TRIM(…)) page key of Company::scope). The predicate check reads the SQL text
 * only, so each GET page is also checked for the other company's item and buyer names.
 */
class TwoCompanyRoutesTest extends JntCompanyTestCase
{
    private const TABLES = ['from_jnts', 'macro_output', 'likha_orders', 'ads_manager_reports'];

    private const ROUTES = [
        '/jnt/remittance?start_date=2026-11-30&end_date=2026-12-01',
        '/jnt/hold?q=&date_range=2026-11-30+to+2026-12-01&group=item_name&per_date=1&lookback_days=3&as_of_date=2026-12-02',
        '/jnt/hold?q=&date_range=2026-11-30+to+2026-12-01&group=page&per_date=0&lookback_days=3&as_of_date=2026-12-02',
        '/owner/private',
        '/owner/private/item-summary?start_date=2026-12-01&end_date=2026-12-01',
        '/item',
        '/likha_order/view',
        '/jnt/item-types/inline?date_from=2026-11-30&date_to=2026-12-01',
        '/jnt/supply',
        '/jnt/item-types/grouped',
        '/jnt/hold/download?date_range=2026-11-30+to+2026-12-01',
        '/jnt/hold/export?date_range=2026-11-30+to+2026-12-01',
    ];

    /** The page route of each company's own page (the gate and pages of /jnt/orders). */
    private const ORDERS = ['likha' => '/jnt/orders?page=Shop+L&date=2026-12-01', 'incepxion' => '/jnt/orders?page=Shop+I&date=2026-12-01'];

    /** The batch of each company's own page (POST; its gate and order reads). */
    private const BATCH = ['likha' => 'Shop L', 'incepxion' => 'Shop I'];

    private const PREDICATE = '/host_scope|macro_output_pages|["`]?(?:PAGE|page_name)["`]?\s*(?:=|in\s*\()|LOWER\(TRIM\(COALESCE\([^)]*\)\)\)\s+(?:not\s+)?in\s*\(/i';

    protected function setUp(): void
    {
        parent::setUp();
        $this->mysqlFunctions();
        $this->twoCompanies();
        foreach (['likha', 'incepxion'] as $co) {
            foreach (['cod_fee_rate' => 0.02, 'cod_fee_vat_rate' => 0.12, 'shipping_fee_per_order' => 36] as $key => $value) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2026-01-01',
                    'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (['Shop L' => ['Sender L', '100', null], 'Shop I' => ['Sender I', '250', 'incepxion']] as $page => [$sender, $cod, $host]) {
            $this->macro($page, ['ITEM_NAME' => 'Item ' . $page, 'COD' => $cod, 'ts_date' => '2026-12-01', 'waybill' => 'H-' . $page]);
            $this->macro($page, ['ITEM_NAME' => 'Item ' . $page, 'COD' => $cod, 'ts_date' => '2026-12-01', 'waybill' => 'S-' . $page]);
            $this->jnt($sender, ['waybill_number' => 'S-' . $page, 'status' => 'Delivered', 'cod' => $cod,
                'signingtime' => '2026-12-01 10:00:00', 'total_shipping_cost' => 36]);
            DB::table('likha_orders')->insert(['date' => '2026-12-01', 'page_name' => $page, 'name' => 'Buyer ' . $page, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'campaign_name' => 'C ' . $page,
                'ad_id' => 'ad-' . $page, 'amount_spent_php' => $cod, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            // A new order and a J&T account for the page, so the batch POST passes its gates and reads its orders.
            $this->macro($page, ['ITEM_NAME' => 'Item ' . $page, 'COD' => $cod]);
            $account = DB::table('jnt_accounts')->insertGetId(['label' => 'Acct ' . $page, 'eccompanyid' => 'ec', 'customerid' => 'cu',
                'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('page_jnt_mappings')->insert(['page' => $page, 'jnt_account_id' => $account, 'host_scope' => $host,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_S_380_10_no_route_reads_a_company_table_without_a_company_predicate(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Http::fake();
        $bad = [];
        $seen = [];
        foreach (['likha', 'incepxion'] as $co) {
            $this->signIn($co);
            $check = function (string $url) use ($co, &$bad, &$seen) {
                foreach (DB::getQueryLog() as $q) {
                    $sql = $q['query'];
                    foreach (self::TABLES as $t) {
                        if (!preg_match('/\b(?:from|join)\s+"' . $t . '"/i', $sql)) continue;
                        $seen[$t] = true;
                        // Spec 409: /jnt/supply's holds read takes the newest ts_date of the table as its upper bound (a
                        // date, no row of any company).
                        if ($sql === 'select max("ts_date") as aggregate from "macro_output"') continue;
                        if (!preg_match(self::PREDICATE, $sql)) $bad[] = "{$co} {$url}: {$sql}";
                    }
                }
            };
            foreach ([...self::ROUTES, self::ORDERS[$co]] as $url) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $response = $this->get($url);
                $this->assertContains($response->status(), [200, 202], "{$co} {$url}");
                // The other company's item and buyer names never show (the text check alone can't see a scope on the
                // wrong table of a statement).
                $other = $co === 'likha' ? 'Shop I' : 'Shop L';
                $body = strtolower((string) $response->getContent()); // the hold export writes names in capitals
                $this->assertStringNotContainsString(strtolower('Item ' . $other), $body, "{$co} {$url}");
                $this->assertStringNotContainsString(strtolower('Buyer ' . $other), $body, "{$co} {$url}");
                $check($url);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->post('/jnt/orders/batch', ['date' => '2026-12-01', 'page' => self::BATCH[$co]])->assertRedirect();
            $this->assertNull(session('error'), "{$co} batch: " . session('error'));
            $this->assertStringStartsWith('Batch created.', (string) session('success'), $co);
            $check('POST /jnt/orders/batch');
        }
        $this->assertSame(self::TABLES, array_values(array_intersect(self::TABLES, array_keys($seen))), 'every table is read by some route');
        $this->assertSame([], array_values(array_unique($bad)));
    }
}
