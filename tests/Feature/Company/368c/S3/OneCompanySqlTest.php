<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\AddressNote;
use App\Models\CardStatement;
use App\Models\DownloadedMacroOutputLog;
use App\Models\NightRunStep;
use App\Services\NightRunSummary;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\Notes;
use App\Services\OrderEncode\OrderPages;
use App\Services\OrderEncode\TelesmsOrders;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c slice 3, "one company changes nothing": with only the server's company (company rows on, no other company
 * active, no page or user naming one) every family of this slice sends today's SQL: no host_scope filter or value, no
 * page list, and the same cache key names.
 */
class OneCompanySqlTest extends SliceS3TestCase
{
    private function assertTodaysSql(array $sql, string $family): void
    {
        $this->assertNotSame([], $sql, $family);
        $text = implode("\n", $sql);
        $this->assertStringNotContainsString('host_scope', $text, $family);
        $this->assertStringNotContainsStringIgnoringCase(' not in ', $text, $family);
        $this->assertStringNotContainsString('1 = 0', $text, $family);
    }

    public function test_S_368c_one_company_keeps_the_sql_of_every_family(): void
    {
        $this->assertTrue(Company::single());
        $this->staffFixed('Shop L');

        // Address notes: the build, the encoder's reads, the screen.
        $this->assertTodaysSql($this->sqlOf(fn () => Artisan::call('order-encode:notes-build', ['--days' => 3])), 'notes build');
        $this->assertSame([null], DB::table('address_notes')->pluck('host_scope')->all());
        $this->assertTodaysSql($this->sqlOf(fn () => (new Notes('likha'))->exact('lahug|cebu|cebu')), 'notes read (order company)');
        $this->assertTodaysSql($this->sqlOf(fn () => (new Notes())->examples('lahug|cebu|cebu')), 'notes examples');
        $this->assertTodaysSql($this->sqlOf(fn () => AddressNote::query()->count()), 'notes screen');

        // Night run: the claim of a step (insert and read back), the summary.
        DB::table('app_settings')->insert(['key' => 'night_macro_import_enabled', 'value' => '1']);
        $this->assertTodaysSql($this->sqlOf(fn () => Artisan::call('night:import', ['kind' => 'macro', 'slot' => '1'])), 'night import');
        $this->assertSame([null], DB::table('night_run_steps')->pluck('host_scope')->all());
        $this->assertTodaysSql($this->sqlOf(fn () => NightRunSummary::build(true)), 'night summary');
        $this->assertTodaysSql($this->sqlOf(fn () => NightRunStep::where('kind', 'astra')->exists()), 'night steps');

        // Card statements and the download log.
        $this->assertTodaysSql($this->sqlOf(fn () => CardStatement::create(['bank' => 'rcbc', 'source_kind' => 'pdf']) && CardStatement::orderByDesc('id')->limit(50)->get()), 'card statements');
        $this->assertTodaysSql($this->sqlOf(fn () => DownloadedMacroOutputLog::create(['timestamp' => '2026-12-10', 'page' => 'Shop L'])
            && Company::table('downloaded_macro_output_logs')->whereIn('timestamp', ['2026-12-10'])->get()), 'download log');

        // TeleSMS stats; the Forbeast pause key keeps its name.
        $this->assertTodaysSql($this->sqlOf(fn () => TelesmsOrders::stats()), 'telesms stats');
        $this->assertSame('forbeast-orders:paused:gw', ForbeastOrders::pauseKey('gw'));
        $this->assertSame('telesms-orders:paused', TelesmsOrders::PAUSE_KEY);

        // The recompute after a live order: the same path as before (no company switch).
        $after = (new \ReflectionMethod(LiveOrder::class, 'afterImport'))->getClosure(app(LiveOrder::class));
        $sql = $this->sqlOf(fn () => $after('10:15 10-12-2026', 'Shop L'));
        $this->assertStringNotContainsString('host_scope', implode("\n", $sql));
        $this->assertStringNotContainsStringIgnoringCase(' not in ', implode("\n", $sql));
    }

    /**
     * Amendment 368c-5 with one company: the order reads are Company::scope's SQL to the letter, the order's company is
     * read with no SQL, the TeleSMS flags keep their names, and the only new SQL is the one insert of the order's
     * macro_output_pages row (page id from the chat or the page settings, host_scope NULL). The import screen is as today.
     */
    public function test_S_368c_5_one_company_reads_are_todays_and_the_new_row_is_the_only_new_sql(): void
    {
        $this->assertTrue(Company::single());
        $this->pageId('Shop L', '1001');
        $id = $this->order('Shop L');

        $same = fn ($q) => [$q->toSql(), $q->getBindings()];
        $this->assertSame($same(Company::scope(DB::table('macro_output'), 'PAGE')), $same(OrderPages::scope(DB::table('macro_output'), 'PAGE')));
        $this->assertSame($same(Company::scope(DB::table('macro_output as mo'), 'mo.PAGE')), $same(OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE')));
        $this->assertSame([], $this->sqlOf(fn () => $this->assertSame('likha', OrderPages::companyOf($id, 'Shop L'))));
        $this->assertSame('telesms-orders:paused', TelesmsOrders::pauseKey());
        $this->assertSame('telesms-orders:has-paused', TelesmsOrders::pausedRowsKey());
        foreach (['notes build' => fn () => Artisan::call('order-encode:notes-build', ['--days' => 3]), 'telesms watch' => fn () => Artisan::call('telesms:orders-resume'),
            'telesms stats' => fn () => TelesmsOrders::stats()] as $family => $work) {
            $this->assertStringNotContainsString('macro_output_pages', implode("\n", $this->sqlOf($work)), $family);
        }

        // The live encode: one more statement, the row's insert. Release review fix 1: plus, once per database
        // connection, the check that macro_output_pages exists (OrderPages::hasTable()); a later order sends only the insert.
        OrderPages::flush();
        $make = fn () => \App\Models\OrderEncode::create([
            'page' => 'Shop L', 'psid' => 0, 'spreadsheet_id' => 'S', 'tab' => 'T', 'mode' => 'live', 'status' => 'done',
            'input' => ['page_id' => '1001', 'fields' => ['date' => '2026-12-10 09:05:00', 'page' => 'Shop L', 'name' => 'Ben Cruz', 'phone' => '09171112222',
                'input' => 'order po', 'shop' => '', 'cxd' => '', 'price' => '']],
            'outputs' => ['name' => 'Ben Cruz', 'phone' => '09171112222', 'address_line' => 'Street 1', 'province' => 'CEBU', 'city' => 'CEBU CITY',
                'barangay' => 'LAHUG', 'item' => '', 'cod' => '', 'remark' => '', 'final' => '', 'proceed' => false],
        ]);
        $first = $make();
        $firstSql = $this->sqlOf(fn () => app(LiveOrder::class)->create($first));
        $check = array_values(array_filter($firstSql, fn ($s) => str_contains($s, 'macro_output_pages') && !str_starts_with($s, 'insert')));
        $this->assertCount(1, $check, 'the table check, once');
        $o = $make();
        $sql = $this->sqlOf(fn () => app(LiveOrder::class)->create($o));
        // (the side-row filter below asserts that the second order sends exactly one macro_output_pages statement, the insert)
        $side = array_values(array_filter($sql, fn ($s) => str_contains($s, 'macro_output_pages')));
        $this->assertCount(1, $side);
        $this->assertStringStartsWith('insert or ignore into "macro_output_pages"', $side[0]);
        $this->assertSame([['1001', null]], DB::table(OrderPages::TABLE)->where('macro_output_id', $o->fresh()->macro_output_id)->get(['page_id', 'host_scope'])->map(fn ($r) => [$r->page_id, $r->host_scope])->all());
        $rest = implode("\n", array_diff($sql, $side));
        $this->assertStringNotContainsString('host_scope', $rest);
        $this->assertStringNotContainsStringIgnoringCase(' not in ', $rest);
    }

    /**
     * Amendment 368c-6 with one company: an import whose pages are all listed reads no channel list and shows today's
     * message; a channel order is saved (no page id, the server's company) and kept off the missing-page line; a real
     * unlisted page is on it. The import's other SQL has no company filter.
     */
    public function test_S_368c_6_one_company_channel_orders_and_unlisted_pages(): void
    {
        $this->assertTrue(Company::single());
        $this->pageId('Shop L', '1001');
        \App\Services\OrderEncode\OrderChannels::set(\App\Services\OrderEncode\OrderChannels::SEED, 'likha');

        $item = null;
        $sql = $this->sqlOf(function () use (&$item) {
            $item = $this->macroImport([$this->macroRow('Shop L', 'Ana Cruz')], 'likha');
        });
        $this->assertSame('Imported successfully.', $item->message);
        $text = implode("\n", $sql);
        $this->assertStringNotContainsString('channel_prefixes', $text);
        $this->assertStringNotContainsString('host_scope', implode("\n", array_filter($sql, fn ($s) => !str_contains($s, 'macro_output_pages'))));
        $this->assertStringNotContainsStringIgnoringCase(' not in ', $text);

        $item = $this->macroImport([$this->macroRow('TELE Ben', 'Ben Reyes'), $this->macroRow('Shop Gone', 'Cora Lim')], 'likha');
        $this->assertSame('Imported successfully. 1 order saved with no page id (Page not in your page list): Shop Gone 1. Add the page to the page settings.', $item->message);
        $rows = DB::table('macro_output as mo')->join(OrderPages::TABLE . ' as mop', 'mop.macro_output_id', '=', 'mo.id')->orderBy('mo.id')
            ->get(['mo.PAGE', 'mop.page_id', 'mop.host_scope'])->map(fn ($r) => [$r->PAGE, $r->page_id, $r->host_scope])->all();
        $this->assertSame([['Shop L', '1001', null], ['TELE Ben', null, null], ['Shop Gone', null, null]], $rows);
        $this->assertSame(['Shop Gone'], array_column(OrderPages::unlisted(), 'page'));
    }
}
