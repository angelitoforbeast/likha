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
    private const SHEET = 'https://docs.google.com/spreadsheets/d/sheet368c5/edit';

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

    public function test_S_368c_5_the_order_and_its_row_are_one_transaction(): void
    {
        Schema::rename(OrderPages::TABLE, 'macro_output_pages_gone');
        try {
            app(LiveOrder::class)->create($this->encode(self::I, '2002'));
            $this->fail('the row could not be written');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame(0, MacroOutput::count()); // the order was rolled back with it
        } finally {
            Schema::rename('macro_output_pages_gone', OrderPages::TABLE);
        }
    }

    /** The real handle() of the Macro import, as $co, on a sheet whose rows are $rows. */
    private function macroImport(array $rows, string $co): MacroImportRunItem
    {
        // The setting is the importing company's (a company model): made as $co.
        $setting = $this->as($co, fn () => MacroGsheetSetting::create(['gsheet_name' => 'Macro', 'sheet_url' => self::SHEET, 'sheet_range' => 'Orders!A2:P']));
        $run = MacroImportRun::create(['status' => 'queued', 'total_settings' => 1]);
        MacroImportRunItem::create(['run_id' => $run->id, 'setting_id' => $setting->id, 'status' => 'queued', 'sheet_url' => self::SHEET, 'sheet_range' => 'Orders!A2:P']);
        $values = new class($rows) {
            public function __construct(private array $rows) {}

            public function get($id, $range)
            {
                return new ValueRange(['values' => $this->rows]);
            }

            public function batchUpdate($id, $body) {}
        };
        $job = new class($run->id) extends ImportMacroFromGoogleSheet {
            public $fake;

            protected function sheets(): Sheets
            {
                return $this->fake;
            }
        };
        $sheets = new Sheets(new \Google_Client());
        $sheets->spreadsheets_values = $values;
        $job->fake = $sheets;
        $this->as($co, fn () => $job->handle());

        return MacroImportRunItem::sole();
    }

    private function macroRow(string $page, string $name): array
    {
        return ['10:15 10-12-2026', $name, '09171234567', 'Blk 5 Lot 3', 'Cebu', 'Cebu City', 'Lahug', 'Glow Serum', '998', $page,
            "FB NAME: {$name}\nHi po, order ko", "ITEM: GLOW SERUM\nPRICE: ₱998", 'cxd', '', 'OK', ''];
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
