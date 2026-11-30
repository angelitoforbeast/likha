<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\ImportLikhaFromGoogleSheet;
use App\Jobs\ImportMacroFromGoogleSheet;
use App\Jobs\SendPurchaseEvent;
use App\Models\MacroGsheetSetting;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\PurchaseEvents;
use App\Services\OrderEncode\Runner;
use App\Services\PageSettings;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 327: aling bagong row ang may Purchase event (S-327.1), ang dalawang switch (S-327.2) at ang transaction (S-327.3.5). */
class PurchaseEventsOrdersTest extends PurchaseEventsTestCase
{
    /** @return array<int, string> */
    private function states(): array
    {
        return DB::table(PurchaseEvents::TABLE)->orderBy('macro_output_id')->pluck('state')->all();
    }

    private function queries(callable $fn): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    // ---- S-327.1: ang mga daan ng order ----

    public function test_s_327_1_1_upload_to_macro_insert_queues_one_event(): void
    {
        $this->go($this->uploadGraph(), runId: 'r1');

        $row = MacroOutput::sole();
        $this->assertSame(1, $this->pushed());
        $e = $this->event($row);
        $this->assertSame([self::PAGE_ID, '998.00', 'queued', $row->created_at->getTimestamp()], [$e->page_id, $e->value, $e->state, (int) $e->event_time]);
    }

    public function test_s_327_1_1_upload_update_with_no_open_row_inserts_and_queues_one_event(): void
    {
        $this->go($this->uploadGraph(['mode' => 'update']), runId: 'r1');

        $this->assertSame([1, 1], [MacroOutput::count(), $this->pushed()]);
    }

    public function test_s_327_1_1_a_live_encode_order_queues_one_event(): void
    {
        $this->gpt();
        $o = $this->liveOrder($this->details());

        $this->assertSame([1, 1], [MacroOutput::count(), $this->pushed()]);
        $this->assertSame(self::PAGE_ID, $this->event((int) $o->macro_output_id)->page_id);
    }

    public function test_s_327_1_1_a_likha_import_queues_nothing(): void
    {
        $m = new \ReflectionMethod(ImportLikhaFromGoogleSheet::class, 'importRow');
        $result = $m->invoke(new ImportLikhaFromGoogleSheet(1), ['10:15 23-10-2026', self::PAGE, 'Ana Cruz', '09171234567', 'Hi po', "ITEM: X\nPRICE: ₱998", 'cxd', '998', ''], 12, 'likha-sheet');

        $this->assertSame('inserted', $result);
        $this->assertSame([1, 0, []], [MacroOutput::count(), $this->pushed(), $this->states()]);
    }

    public function test_s_327_1_1_a_macro_import_queues_nothing(): void
    {
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2025_07_11_111227_create_macro_gsheet_settings_table.php',
            'database/migrations/2025_07_12_183927_add_gsheet_name_to_macro_gsheet_settings_table.php',
            'database/migrations/2026_05_18_120000_add_is_archived_to_macro_gsheet_settings.php',
            'database/migrations/2026_01_08_232304_create_macro_import_runs_table.php',
            'database/migrations/2026_01_08_232305_create_macro_import_run_items_table.php',
            'database/migrations/2026_06_30_000200_add_cancel_requested_to_macro_import_runs.php',
        ]]);
        $sheet = ['sheet_url' => 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcd/edit', 'sheet_range' => 'Orders!A2:P'];
        $setting = MacroGsheetSetting::create(['gsheet_name' => 'Macro'] + $sheet);
        $run = MacroImportRun::create(['status' => 'queued', 'total_settings' => 1]);
        MacroImportRunItem::create(['run_id' => $run->id, 'setting_id' => $setting->id, 'status' => 'queued'] + $sheet);
        $job = new class($run->id) extends ImportMacroFromGoogleSheet {
            public $fake;

            protected function sheets(): Sheets
            {
                return $this->fake;
            }
        };
        $job->fake = new Sheets(new \Google_Client());
        $job->fake->spreadsheets_values = new class {
            public function get($id, $range)
            {
                return new ValueRange(['values' => [['10:15 23-10-2026', '', '09171234567', 'Blk 5', 'Cebu', 'Cebu City', 'Lahug', 'Glow', '998', 'Page Uno',
                    "FB NAME: Ana Cruz\nHi po", "ITEM: X\nPRICE: ₱998", 'cxd', '', 'OK', '']]]);
            }

            public function batchUpdate($id, $body)
            {
            }
        };
        $job->handle();

        $this->assertSame('done', MacroImportRunItem::sole()->status);
        $this->assertSame([1, 0, []], [MacroOutput::count(), $this->pushed(), $this->states()]);
    }

    public function test_s_327_1_1_the_csv_command_and_a_staff_edit_queue_nothing(): void
    {
        Storage::fake(config('filesystems.default'));
        $file = storage_path('app/csv/macro_output.csv');
        $this->assertFalse(is_file($file), 'no real file is replaced');
        Storage::put('csv/macro_output.csv', "PAGE,COD,botcake_psid\nPage Uno,998,7001");
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, "PAGE,COD,botcake_psid\nPage Uno,998,7001"); // the command reads storage/app directly
        try {
            $this->artisan('csv:import')->assertSuccessful();
        } finally {
            @unlink($file);
            @rmdir(dirname($file));
        }
        $row = MacroOutput::sole();
        $row->COD = '500';
        $row->save();

        $this->assertSame([0, []], [$this->pushed(), $this->states()]);
    }

    public function test_s_327_1_1_only_the_two_live_order_paths_queue_an_event(): void
    {
        $calls = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php') continue;
            $n = substr_count((string) file_get_contents($f->getPathname()), 'PurchaseEvents::created(');
            if ($n) $calls[$f->getBasename()] = $n;
        }

        $this->assertSame(['LiveOrder.php' => 2], $calls);
    }

    public function test_s_327_1_2_the_same_run_an_update_and_a_retry_that_finds_its_row_queue_nothing_more(): void
    {
        $this->go($this->uploadGraph(), runId: 'r1');
        $this->go($this->uploadGraph(), runId: 'r1'); // parehong takbo: "already"
        $this->go($this->uploadGraph(['mode' => 'update']), input: 'dagdag po', runId: 'r2'); // ang bukas na row ay ina-update
        $this->assertSame([1, 1], [MacroOutput::count(), $this->pushed()]);

        $o = OrderEncode::where('macro_output_id', MacroOutput::sole()->id)->first();
        $this->assertSame(MacroOutput::sole()->id, app(LiveOrder::class)->create($o)->id);
        $this->assertSame([1, 1], [MacroOutput::count(), $this->pushed()]);
    }

    public function test_s_327_1_2_a_re_encoded_open_row_and_a_second_order_not_accepted_queue_nothing_more(): void
    {
        $o = $this->heldOrder();
        $this->assertSame(1, $this->pushed());
        $this->liveOrder($this->details()); // ang bukas na row ay na-encode ulit
        $this->assertSame([1, 1], [MacroOutput::count(), $this->pushed()]);

        MacroOutput::whereKey($o->macro_output_id)->update(['STATUS' => 'PROCEED']);
        $this->liveOrder($this->details());
        $this->assertSame([1, 1], [MacroOutput::count(), $this->pushed()]);
    }

    public function test_s_327_1_2_a_later_order_of_the_same_customer_is_a_new_row_and_a_new_event(): void
    {
        $this->go($this->uploadGraph(), runId: 'r1');
        $this->go($this->uploadGraph(), runId: 'r2');

        $this->assertSame([2, 2, ['queued', 'queued']], [MacroOutput::count(), $this->pushed(), $this->states()]);
    }

    public function test_s_327_1_2_shadow_mode_queues_nothing(): void
    {
        $this->gpt();
        $o = OrderEncode::create(['page' => self::PAGE, 'psid' => self::PSID, 'spreadsheet_id' => self::ORDERS, 'tab' => 'All Orders', 'row_number' => 9,
            'mode' => 'shadow', 'status' => 'queued', 'input' => ['row' => $this->withCxd($this->details())]]);
        app(Runner::class)->run($o);

        $this->assertSame([0, 0, []], [MacroOutput::count(), $this->pushed(), $this->states()]);
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function badIds(): array
    {
        return [
            'no psid' => [null, '1001'], 'blank psid' => ['', '1001'], 'psid with letters' => ['12ab', '1001'], 'psid zero' => ['0', '1001'],
            'psid with a newline' => ["7001\n", '1001'], 'full-width psid' => ['７００１', '1001'], 'psid of 33 digits' => [str_repeat('1', 33), '1001'],
            'page id with a path' => ['7001', '1001/../x'], 'page id of 33 digits' => ['7001', str_repeat('1', 33)], 'negative page id' => ['7001', '-5'],
        ];
    }

    #[DataProvider('badIds')]
    public function test_s_327_1_3_a_bad_psid_or_page_id_gets_no_state_and_no_job(mixed $psid, mixed $pageId): void
    {
        $this->newOrder(['botcake_psid' => $psid], $pageId);

        $this->assertSame([0, []], [$this->pushed(), $this->states()]);
    }

    public function test_s_327_1_3_a_run_without_a_page_id_uses_the_pages_own_and_none_means_no_event(): void
    {
        $this->assertSame(self::PAGE_ID, $this->event($this->newOrder([], 0))->page_id);
        $this->turn('on', 'Page Dos');
        $this->newOrder(['PAGE' => 'Page Dos'], null);

        $this->assertCount(1, $this->states());
    }

    // ---- S-327.2: ang dalawang switch ----

    public function test_s_327_2_1_both_switches_at_their_defaults_add_no_row_job_call_or_query(): void
    {
        config(['purchase_events.since' => (require base_path('config/purchase_events.php'))['since']]);
        $row = MacroOutput::create(['PAGE' => 'Page Dos', 'COD' => '998', 'botcake_psid' => '7001']);
        $this->assertNull(PurchaseEvents::since());
        $this->assertSame(0, $this->queries(fn () => PurchaseEvents::created($row, '1001')), 'site off: the settings are not read either');

        // Naka-on ang site, walang setting ang page: isang basa ng setting, mula sa cache kapag mainit.
        config(['purchase_events.since' => '2026-01-01T00:00:00+08:00']);
        app(PageSettings::class)->get('Page Dos', 'botcake', 'page_id');
        $this->assertSame(0, $this->queries(fn () => PurchaseEvents::created($row, '1001')));
        $this->assertSame([0, [], []], [$this->pushed(), $this->states(), $this->seen]);
    }

    /** @return array<string, array{0: ?string, 1: string, 2: int}> */
    public static function switches(): array
    {
        return [
            'both on' => ['2026-01-01T00:00:00+08:00', 'on', 1],
            'site on, page off' => ['2026-01-01T00:00:00+08:00', 'off', 0],
            'site on, page yes' => ['2026-01-01T00:00:00+08:00', 'yes', 0],
            'site off, page on' => ['', 'on', 0],
            'unreadable time' => ['not a time', 'on', 0],
            'future time' => ['2026-10-23T10:20:01+08:00', 'on', 0],
        ];
    }

    #[DataProvider('switches')]
    public function test_s_327_2_2_both_switches_must_be_on(?string $since, string $page, int $events): void
    {
        config(['purchase_events.since' => $since]);
        $this->turn('on');
        if ($page !== 'on') {
            DB::table('page_settings')->where('provider', 'meta')->where('active', true)->update(['value' => $page]);
            PageSettings::forget(self::PAGE);
        }
        $this->newOrder();

        $this->assertSame([$events, $events], [$this->pushed(), count($this->states())]);
    }

    public function test_s_327_2_2_a_row_made_before_go_live_never_sends(): void
    {
        config(['purchase_events.since' => '']);
        $old = $this->newOrder();
        $this->at(60);
        config(['purchase_events.since' => '2026-10-23T10:20:30+08:00']);
        PurchaseEvents::created($old, self::PAGE_ID);
        config(['purchase_events.since' => '2026-01-01T00:00:00+08:00']);
        PurchaseEvents::created(MacroOutput::find($old->id), self::PAGE_ID); // binasa mula sa database: hindi bagong gawa

        $this->assertSame([0, []], [$this->pushed(), $this->states()]);
    }

    public function test_s_327_2_2_either_switch_turned_off_after_queueing_stops_the_order_for_good(): void
    {
        $a = $this->newOrder();
        $this->turn('off');
        $this->work();
        $this->turn('on');
        $b = $this->newOrder();
        config(['purchase_events.since' => '']);
        $this->work();
        config(['purchase_events.since' => '2026-01-01T00:00:00+08:00']);
        $c = $this->newOrder();
        config(['purchase_events.since' => '2026-10-23T10:20:01+08:00']); // bagong go-live, pagkatapos ng order
        $this->at(5);
        $this->work();
        config(['purchase_events.since' => '2026-01-01T00:00:00+08:00']);
        $this->at(86400);
        $this->sweep();

        foreach ([$a, $b, $c] as $row) $this->assertSame('skipped:off', $this->event($row)->state);
        $this->assertSame([], $this->seen);
    }

    public function test_s_327_2_3_no_table_yet_orders_work_and_nothing_is_sent_in_either_order_of_deploy(): void
    {
        Schema::drop(PurchaseEvents::TABLE);
        Cache::flush();
        $this->go($this->uploadGraph(), runId: 'r1');
        $this->assertSame([1, 0, []], [MacroOutput::count(), $this->pushed(), $this->seen]);
        $this->assertSame(0, app(PurchaseEvents::class)->sweep()['queued']);
        $this->send(1);

        $m = require base_path(self::MIGRATION);
        $m->up();
        $m->up(); // ulit: walang ginagawa
        $this->newOrder();
        $this->assertSame(1, $this->pushed());
        $m->down();
        $this->assertTrue(Schema::hasTable('macro_output') && !Schema::hasTable(PurchaseEvents::TABLE));
    }

    public function test_s_327_2_3_a_failing_queue_settings_cache_or_table_never_stops_the_order(): void
    {
        $bus = \Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $bus->shouldReceive('dispatch')->andThrow(new \RuntimeException('queue down'));
        $real = app(\Illuminate\Contracts\Bus\Dispatcher::class);
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
        $row = $this->newOrder();
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $real);
        $this->assertSame('queued', $this->event($row)->state, 'the sweep queues it again');

        $this->app->bind(PurchaseEvents::class, fn () => throw new \RuntimeException('settings down'));
        $this->assertNull($this->event($this->newOrder()));
        $this->app->bind(PurchaseEvents::class);

        Cache::shouldReceive('get')->andThrow(new \RuntimeException('cache down'));
        Cache::shouldReceive('store', 'lock', 'add', 'put', 'many')->andThrow(new \RuntimeException('cache down'));
        $this->assertNull($this->event($this->newOrder()));
        $this->assertSame(3, MacroOutput::count());
    }

    // ---- S-327.3.5 ----

    public function test_s_327_3_5_a_rolled_back_order_sends_nothing_and_a_nested_one_waits_for_the_outer_commit(): void
    {
        try {
            DB::transaction(function () {
                $this->newOrder();
                throw new \LogicException('after the row was made');
            });
        } catch (\LogicException) {
        }
        $this->assertSame([0, 0, []], [MacroOutput::count(), $this->pushed(), $this->states()]);

        DB::beginTransaction();
        DB::transaction(fn () => $this->newOrder());
        $this->assertSame([0, []], [$this->pushed(), $this->states()], 'not before the outer commit');
        DB::commit();
        $this->assertSame([1, ['queued']], [$this->pushed(), $this->states()]);

        DB::transaction(function () {
            try {
                DB::transaction(function () {
                    $this->newOrder();
                    throw new \LogicException('inner');
                });
            } catch (\LogicException) {
            }
            $this->newOrder();
        });
        $this->assertSame([2, 2], [$this->pushed(), count($this->states())], 'only the outer order');
    }

    public function test_s_327_3_5_the_job_holds_only_the_order_id_and_runs_on_the_shared_database_queue(): void
    {
        $job = new SendPurchaseEvent(55);
        $own = array_diff_key(get_object_vars($job), get_class_vars(SendPurchaseEvent::class));
        $this->assertSame([], $own);
        $this->assertSame([55, 'database', 'default', 90], [$job->rowId, $job->connection, $job->queue, $job->timeout]);
        $this->assertGreaterThan(60, $job->timeout);
        $this->assertGreaterThan($job->timeout, (int) config('queue.connections.database.retry_after'));
    }
}
