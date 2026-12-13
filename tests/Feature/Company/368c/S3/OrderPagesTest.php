<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Jobs\ImportLikhaFromGoogleSheet;
use App\Jobs\ImportMacroFromGoogleSheet;
use App\Models\MacroGsheetSetting;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\Input;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\OrderChannels;
use App\Services\OrderEncode\OrderPages;
use App\Services\OrderEncode\TelesmsOrders;
use App\Support\Company;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Amendment 368c-5: macro_output_pages (the page id and the company of each new order) in the four paths that create
 * orders, never a refused order, the reads by the row then the page name, the owner's list, and the TeleSMS pause and
 * --company (D6) per company. Shop L (page id 1001) is likha's, the server's company; Shop I (2002) incepxion's.
 */
class OrderPagesTest extends SliceS3TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageId(self::L, '1001');
        $this->pageId(self::I, '2002');
        Cache::flush();
    }

    private function sideRow(int $id): ?array
    {
        $r = DB::table(OrderPages::TABLE)->where('macro_output_id', $id)->first(['page_id', 'host_scope']);

        return $r ? [$r->page_id, $r->host_scope] : null;
    }

    private function encode(string $page, ?string $pageId): OrderEncode
    {
        return OrderEncode::create([
            'page' => $page, 'psid' => 0, 'spreadsheet_id' => 'S', 'tab' => 'T', 'mode' => 'live', 'status' => 'done',
            'input' => ['page_id' => $pageId, 'fields' => ['date' => '2026-12-10 09:05:00', 'page' => $page, 'name' => 'Ben Cruz', 'phone' => '09171112222',
                'input' => 'order po', 'shop' => '', 'cxd' => '', 'price' => '']],
            'outputs' => ['name' => 'Ben Cruz', 'phone' => '09171112222', 'address_line' => 'Street 1', 'province' => 'CEBU', 'city' => 'CEBU CITY',
                'barangay' => 'LAHUG', 'item' => '', 'cod' => '', 'remark' => '', 'final' => '', 'proceed' => false],
        ]);
    }

    private function input(string $page): Input
    {
        return new Input(['date' => '2026-12-10 09:05:00', 'page' => $page, 'name' => 'Ana Reyes', 'phone' => '09171234567', 'input' => 'order po',
            'shop' => "ITEM: GLOW SERUM\nPRICE: ₱998", 'cxd' => '', 'price' => '998']);
    }

    public function test_S_368c_5_the_live_encode_writes_the_chats_page_id_and_that_pages_company(): void
    {
        $i = app(LiveOrder::class)->create($this->encode(self::I, '2002'));
        $l = app(LiveOrder::class)->create($this->encode(self::L, '1001'));

        $this->assertSame(['2002', 'incepxion'], $this->sideRow($i->id));
        $this->assertSame(['1001', null], $this->sideRow($l->id)); // the server's own company: NULL (368a)
    }

    public function test_S_368c_5_upload_to_macro_writes_the_chats_page_id_even_when_the_page_name_is_unknown(): void
    {
        // The owner's case: Upload to macro sent only the page name. The chat's page id is now kept with the order.
        $made = app(LiveOrder::class)->insertRaw($this->encode('Shop I (renamed)', '2002'), $this->input('Shop I (renamed)'));

        $this->assertSame(['2002', 'incepxion'], $this->sideRow($made->id));
        $this->assertSame('incepxion', OrderPages::companyOf($made->id, 'Shop I (renamed)'));
    }

    /**
     * Release review (blocker, overrides slice 3's "the order is rolled back too"): a failing side insert keeps the order
     * and logs ORDER_PAGE_ROW_FAILED with the order id, the class and the message.
     */
    public function test_S_368c_5_a_failing_side_row_keeps_the_order_and_is_logged(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($m) use (&$logged) { if ($m->message === 'ORDER_PAGE_ROW_FAILED') $logged[] = $m->context; });
        $this->assertTrue(OrderPages::hasTable()); // remembered: the table goes away after the check, so the insert throws
        Schema::rename(OrderPages::TABLE, 'macro_output_pages_gone');
        try {
            $made = app(LiveOrder::class)->create($this->encode(self::I, '2002'));
        } finally {
            Schema::rename('macro_output_pages_gone', OrderPages::TABLE);
        }

        $this->assertSame(1, MacroOutput::count());
        $this->assertSame($made->id, MacroOutput::first()->id);
        $this->assertNull($this->sideRow($made->id));
        $this->assertCount(1, $logged);
        $this->assertSame(['order_id', 'class', 'message'], array_keys($logged[0]));
        $this->assertSame($made->id, $logged[0]['order_id']);
        $this->assertSame(\Illuminate\Database\QueryException::class, $logged[0]['class']);
    }
    public function test_S_368c_5_the_macro_import_resolves_the_page_id_by_name_and_saves_an_unknown_page_with_the_importers_company(): void
    {
        $item = $this->macroImport([$this->macroRow(self::I, 'Ana Cruz'), $this->macroRow('Shop Gone', 'Ben Reyes'), $this->macroRow('Shop Gone', 'Cora Lim')], 'incepxion');

        $this->assertSame('done', $item->status);
        $this->assertSame(3, $item->inserted); // never refused
        $rows = MacroOutput::orderBy('id')->get(['id', 'PAGE']);
        $this->assertSame([['2002', 'incepxion'], [null, 'incepxion'], [null, 'incepxion']], $rows->map(fn ($r) => $this->sideRow($r->id))->all());
        $this->assertStringContainsString('2 orders saved with no page id (Page not in your page list): Shop Gone 2. Add the page to the page settings.', (string) $item->message);

        // The owner's No company list (D9 screen): the page, its orders and the reason.
        $this->assertSame([['page' => 'Shop Gone', 'orders' => 2, 'reason' => OrderPages::NOT_LISTED]],
            array_map(fn ($r) => array_diff_key($r, ['last_seen' => 1]), OrderPages::unlisted()));
    }

    public function test_S_368c_6_a_channel_order_is_saved_with_no_page_id_and_is_never_listed_a_real_unlisted_page_is(): void
    {
        OrderChannels::set('Tele, rid ,,tele', 'incepxion'); // the owner's list: case, spaces, blanks and repeats cleaned
        OrderChannels::set('tcp', 'likha');
        $this->assertSame('tele,rid', OrderChannels::text('incepxion'));

        $item = $this->macroImport([
            $this->macroRow(self::I, 'Ana Cruz'),
            $this->macroRow('TELE  Ana', 'Ben Reyes'),       // a channel of the importing company (prefix + space)
            $this->macroRow('RID', 'Cora Lim'),              // a channel (the prefix alone)
            $this->macroRow('Telemarketing X', 'Dan Sy'),    // not a channel: "tele" must be followed by a space or the end
            $this->macroRow('TCP Mark', 'Eve Tan'),          // likha's channel, not the importer's
            $this->macroRow('Shop Gone', 'Fay Uy'),          // a real page that is not in the page list
        ], 'incepxion');

        $this->assertSame(6, $item->inserted); // never refused
        $side = MacroOutput::orderBy('id')->get(['id', 'PAGE'])->mapWithKeys(fn ($r) => [$r->PAGE => $this->sideRow($r->id)])->all();
        $this->assertSame([self::I => ['2002', 'incepxion'], 'TELE  Ana' => [null, 'incepxion'], 'RID' => [null, 'incepxion'],
            'Telemarketing X' => [null, 'incepxion'], 'TCP Mark' => [null, 'incepxion'], 'Shop Gone' => [null, 'incepxion']], $side);
        $this->assertStringContainsString('3 orders saved with no page id (Page not in your page list): Telemarketing X 1, TCP Mark 1, Shop Gone 1.', (string) $item->message);
        $this->assertStringNotContainsString('TELE', str_replace('Telemarketing', '', (string) $item->message));
        $this->assertStringNotContainsString('RID', (string) $item->message);

        // The owner's list: by each order's company's channels.
        $this->assertEqualsCanonicalizing(['Telemarketing X', 'TCP Mark', 'Shop Gone'], array_column(OrderPages::unlisted(), 'page'));
        OrderChannels::set('tele,rid,tcp', 'incepxion'); // the owner adds a channel: the list follows at once
        $this->assertEqualsCanonicalizing(['Telemarketing X', 'Shop Gone'], array_column(OrderPages::unlisted(), 'page'));
        $this->assertTrue(OrderChannels::is('tcp mark', 'incepxion'));
        $this->assertFalse(OrderChannels::is('', 'incepxion'));
    }

    public function test_S_368c_6_the_owner_sees_and_edits_the_list_on_the_import_settings_of_their_company(): void
    {
        $this->twoCompanies();
        OrderChannels::set('4ro,tele,tcp,rid', 'likha');
        $ceo = $this->userOf('incepxion');

        $this->actingAs($ceo)->get('/order-encode/final')->assertOk()->assertSee(OrderChannels::LABEL)->assertSee('name="order_channels"', false);
        $this->actingAs($ceo)->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 10, 'order_channels' => 'TELE, rid'])->assertRedirect();
        $this->assertSame('tele,rid', OrderChannels::text('incepxion'));
        $this->assertSame('4ro,tele,tcp,rid', OrderChannels::text('likha')); // the other company's list is untouched
        $this->assertSame('tele,rid', $this->actingAs($ceo)->get('/order-encode/final')->assertOk()->viewData('import')['order_channels']);

        $this->actingAs($ceo)->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 10])->assertRedirect(); // no field: unchanged
        $this->assertSame('tele,rid', OrderChannels::text('incepxion'));
        $this->actingAs($ceo)->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 10, 'order_channels' => ''])->assertRedirect(); // emptied
        $this->assertSame('', OrderChannels::text('incepxion'));
        $this->actingAs($this->userOf('incepxion', 'Marketing'))->post('/order-encode/import-settings', ['switch' => 'off', 'cap' => 10, 'order_channels' => 'x'])->assertNotFound();
        $this->assertSame('', OrderChannels::text('incepxion'));
    }

    public function test_S_368c_6_the_seed_writes_the_servers_company_list_only_when_it_is_missing(): void
    {
        $seed = require base_path('database/migrations/2026_12_11_368330_seed_order_channel_prefixes.php');
        DB::table('app_settings')->where('key', 'like', 'company.%.orders.channel_prefixes')->delete();

        $seed->up();
        $this->assertSame(['company.likha.orders.channel_prefixes' => '4ro,tele,tcp,rid'],
            DB::table('app_settings')->where('key', 'like', 'company.%.orders.channel_prefixes')->pluck('value', 'key')->all());
        $this->assertSame(['4ro', 'tele', 'tcp', 'rid'], OrderChannels::prefixes('likha'));
        $this->assertSame([], OrderChannels::prefixes('incepxion'));

        OrderChannels::set('4ro,tele', 'likha'); // the owner's edit survives a rerun
        $seed->up();
        $this->assertSame('4ro,tele', OrderChannels::text('likha'));
        $this->assertFalse(OrderChannels::is('ff Shop', 'likha')); // ff and manual: pending, not channels
        $this->assertFalse(OrderChannels::is('manual', 'likha'));
    }

    public function test_S_368c_5_the_likha_import_writes_the_row_and_lists_an_unknown_page(): void
    {
        $job = new ImportLikhaFromGoogleSheet(1);
        $row = fn (string $page, string $name) => ['10:15 10-12-2026', $page, $name, '09171234567', 'Hi po', "ITEM: GLOW SERUM\nQUANTITY: 1\nPRICE: ₱998", '- City: Cebu City', '998', ''];
        $import = (new \ReflectionMethod(ImportLikhaFromGoogleSheet::class, 'importRow'))->getClosure($job);

        $this->assertSame('inserted', $this->as('likha', fn () => $import($row(self::L, 'Ana Cruz'), 2, 'sheet')));
        $this->assertSame('inserted', $this->as('likha', fn () => $import($row('Shop Gone', 'Ben Reyes'), 3, 'sheet')));

        $ids = MacroOutput::orderBy('id')->pluck('id')->all();
        $this->assertSame([['1001', null], [null, null]], array_map(fn ($id) => $this->sideRow($id), $ids));
        $this->assertSame(['Shop Gone' => 1], (new \ReflectionProperty(ImportLikhaFromGoogleSheet::class, 'unlisted'))->getValue($job));
    }

    public function test_S_368c_5_reads_use_the_orders_row_and_fall_back_to_the_page_name(): void
    {
        $renamed = $this->order('Shop I (renamed)');                    // incepxion's order; its page was renamed since
        DB::table(OrderPages::TABLE)->insert(['macro_output_id' => $renamed, 'page_id' => '2002', 'host_scope' => 'incepxion', 'created_at' => now()]);
        $old = $this->order(self::I);                                     // made before 368c-5: no row, by its page name
        $ownL = $this->order(self::L);
        DB::table(OrderPages::TABLE)->insert(['macro_output_id' => $ownL, 'page_id' => '1001', 'host_scope' => null, 'created_at' => now()]);
        $oldL = $this->order(self::L);

        $ids = fn (string $co) => $this->as($co, fn () => OrderPages::scope(DB::table('macro_output'), 'PAGE')->orderBy('id')->pluck('id')->all());
        $this->assertSame([$renamed, $old], $ids('incepxion'));
        $this->assertSame([$ownL, $oldL], $ids('likha'));
        $this->assertSame('incepxion', OrderPages::companyOf($renamed, 'Shop I (renamed)'));
        $this->assertSame('likha', OrderPages::companyOf($ownL, self::L));
        $this->assertSame('incepxion', OrderPages::companyOf($old, self::I));

        // An aliased read (the timetable's mo.PAGE) and a converted family: TeleSMS stats count the renamed page's order.
        $this->assertSame([$renamed, $old], $this->as('incepxion', fn () => OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE')->orderBy('mo.id')->pluck('mo.id')->all()));
        DB::table('macro_output_telesms')->insert(['macro_output_id' => $renamed, 'state' => TelesmsOrders::SENT, 'ts_date' => '2026-12-10', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['2026-12-10' => [TelesmsOrders::SENT => 1]], $this->as('incepxion', fn () => TelesmsOrders::stats()));
        $this->assertSame([], $this->as('likha', fn () => TelesmsOrders::stats()));
    }

    public function test_S_368c_5_q2_telesms_pause_and_its_watch_are_per_company(): void
    {
        $this->assertSame('telesms-orders:paused', $this->as('likha', fn () => TelesmsOrders::pauseKey()));
        $this->assertSame('telesms-orders:has-paused', $this->as('likha', fn () => TelesmsOrders::pausedRowsKey()));
        $this->assertSame('telesms-orders:paused:incepxion', $this->as('incepxion', fn () => TelesmsOrders::pauseKey()));

        $l = $this->order(self::L);
        $i = $this->order(self::I);
        foreach ([$l, $i] as $id) {
            DB::table('macro_output_telesms')->insert(['macro_output_id' => $id, 'state' => TelesmsOrders::PAUSED, 'ts_date' => '2026-12-10',
                'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        }

        // The watch runs for one company: only its paused sends give up (or are probed with its key).
        Artisan::call('telesms:orders-resume');
        $this->assertSame([TelesmsOrders::GAVE_UP, TelesmsOrders::PAUSED], [TelesmsOrders::state($l), TelesmsOrders::state($i)]);
        Artisan::call('telesms:orders-resume', ['--company' => 'incepxion']);
        $this->assertSame(TelesmsOrders::GAVE_UP, TelesmsOrders::state($i));
    }
}
