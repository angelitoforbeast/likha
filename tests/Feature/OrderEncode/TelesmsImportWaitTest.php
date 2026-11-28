<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\ImportLikhaFromGoogleSheet;
use App\Jobs\ImportMacroFromGoogleSheet;
use App\Jobs\SendOrderToTelesms;
use App\Models\MacroGsheetSetting;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 320: a row written by either sheet import is 'waiting' and released a short time after the insert, so its phone is
 * judged when it is sent, not at the insert (a bulk import fills or fixes the phone after the row is made). Exactly one POST
 * whatever fires: the delayed release, the sweep, a retry, a re-import of the same row or the recheck command.
 *
 * The Likha import runs through its real row loop (processValues) with a fake Sheets service; the Macro import through its
 * real handle() with a fake sheet. Send jobs run only when due, the way a worker takes them.
 */
class TelesmsImportWaitTest extends TelesmsTestCase
{
    private const SHEET = 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcd/edit';

    /** @var array<int, int> the jobs already run */
    private array $done = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2025_07_11_111227_create_macro_gsheet_settings_table.php',
            'database/migrations/2025_07_12_183927_add_gsheet_name_to_macro_gsheet_settings_table.php',
            'database/migrations/2026_05_18_120000_add_is_archived_to_macro_gsheet_settings.php',
            'database/migrations/2026_01_08_232304_create_macro_import_runs_table.php',
            'database/migrations/2026_01_08_232305_create_macro_import_run_items_table.php',
            'database/migrations/2026_06_30_000200_add_cancel_requested_to_macro_import_runs.php',
        ]]);
    }

    /** The raw A..I of the Likha "TO WEBSITE" tab. */
    private function likhaRow(string $phone = '09171234567', string $name = 'Ana Cruz', string $date = '10:15 23-10-2026'): array
    {
        return [$date, self::PAGE, $name, $phone, 'Hi po, order ko 2 pcs', "ITEM: GLOW SERUM\nQUANTITY: 2\nPRICE: ₱998", "- Province: Cebu\n- City: Cebu City", '998', ''];
    }

    /** The Likha import's real row loop over $rows (from sheet row 12), with a fake Sheets service for the DONE marks. */
    private function likha(array $rows): array
    {
        $values = new class {
            public array $written = [];

            public function batchUpdate($id, $body)
            {
                $this->written[] = $body;
            }
        };
        $sheets = new \Google_Service_Sheets(new \Google_Client());
        $sheets->spreadsheets_values = $values;
        $counters = ['processed' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0];
        $m = new \ReflectionMethod(ImportLikhaFromGoogleSheet::class, 'processValues');
        $m->invokeArgs(new ImportLikhaFromGoogleSheet(1), [$rows, 12, 'TO WEBSITE', $sheets, 'likha-sheet', &$counters]);

        return $counters;
    }

    /** One row of the Macro sheet, A..P (P blank = not imported yet; O must not be blank). */
    private function macroRow(string $fbName, string $phone, string $date = '10:15 23-10-2026', string $fullName = ''): array
    {
        return [$date, $fullName, $phone, 'Blk 5 Lot 3', 'Cebu', 'Cebu City', 'Lahug', 'Glow Serum', '998', self::PAGE,
            "FB NAME: {$fbName}\nHi po, order ko", "ITEM: GLOW SERUM\nPRICE: ₱998", 'cxd', '', 'OK', ''];
    }

    /** The Macro import's real handle() on a setting whose sheet is $rows. */
    private function macro(array $rows): void
    {
        $setting = MacroGsheetSetting::create(['gsheet_name' => 'Macro', 'sheet_url' => self::SHEET, 'sheet_range' => 'Orders!A2:P']);
        $run = MacroImportRun::create(['status' => 'queued', 'total_settings' => 1]);
        $item = MacroImportRunItem::create(['run_id' => $run->id, 'setting_id' => $setting->id, 'status' => 'queued', 'sheet_url' => self::SHEET, 'sheet_range' => 'Orders!A2:P']);

        $values = new class($rows) {
            public function __construct(private array $rows)
            {
            }

            public function get($id, $range)
            {
                return new ValueRange(['values' => $this->rows]);
            }

            public function batchUpdate($id, $body)
            {
            }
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
        $job->handle();

        $item->refresh();
        $this->assertSame('done', $item->status, (string) $item->message);
    }

    /** Runs the send jobs that a worker would take now. @return int how many ran */
    private function dueSends(): int
    {
        $n = 0;
        do {
            $ran = 0;
            foreach (Queue::pushed(SendOrderToTelesms::class) as $job) {
                if (in_array(spl_object_id($job), $this->done, true)) continue;
                $at = $job->delay;
                if ($at instanceof \DateTimeInterface && $at->getTimestamp() > now()->getTimestamp()) continue;
                $this->done[] = spl_object_id($job);
                $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
                $ran++;
            }
            $n += $ran;
        } while ($ran > 0);

        return $n;
    }

    private function wait(): int
    {
        return TelesmsOrders::importWaitSeconds();
    }

    // S-320.1: an imported row waits, and its phone is judged when it is sent.

    public function test_s_320_1_1_a_likha_row_imported_with_a_blank_phone_and_filled_by_a_reimport_before_the_release_is_posted_with_that_phone(): void
    {
        $this->assertSame(1, $this->likha([$this->likhaRow('')])['inserted']);
        $row = MacroOutput::sole();
        $this->assertNull($row->{'PHONE NUMBER'});
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));
        $this->dueSends();
        $this->assertSame([], $this->posts());

        // The next import pass reads the same sheet row with the phone filled: the existing row gets it.
        $this->travel(30)->seconds();
        $this->assertSame(1, $this->likha([$this->likhaRow('0917 123 4567')])['updated']);
        $this->travel($this->wait() - 30)->seconds();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('9171234567', $this->posts()[0]->data()['customer_phone']);
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_320_1_1_a_macro_row_imported_with_an_invalid_phone_and_fixed_before_the_release_is_posted_with_the_fixed_phone(): void
    {
        $this->macro([$this->macroRow('Ben Reyes', '12345', '10:15 23-10-2026', 'Ben Reyes')]);
        $row = MacroOutput::sole();
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));

        $this->travel(20)->seconds();
        MacroOutput::whereKey($row->id)->update(['PHONE NUMBER' => '0917-123-4567']); // fixed by staff or a later pass
        $this->dueSends();
        $this->assertSame([], $this->posts());
        $this->travel($this->wait() - 20)->seconds();
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame(['Ben Reyes', '9171234567'], [$this->posts()[0]->data()['customer_name'], $this->posts()[0]->data()['customer_phone']]);
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_320_1_2_a_phone_still_invalid_at_send_time_is_skipped_invalid_phone_from_either_import(): void
    {
        $this->likha([$this->likhaRow('')]);
        $this->macro([$this->macroRow('Ben Reyes', '12345')]);
        [$likha, $macro] = MacroOutput::orderBy('id')->get()->all();
        $this->assertSame([TelesmsOrders::WAITING, TelesmsOrders::WAITING], [$this->state($likha), $this->state($macro)]);

        $this->travel($this->wait())->seconds();
        $this->dueSends();

        $this->assertSame([], $this->posts());
        $this->assertSame([TelesmsOrders::INVALID_PHONE, TelesmsOrders::INVALID_PHONE], [$this->state($likha), $this->state($macro)]);
    }

    public function test_s_320_1_3_the_wait_is_one_setting_of_about_ninety_seconds_and_the_release_job_is_delayed_by_it(): void
    {
        $this->assertSame(90, $this->wait());
        config(['telesms.order_feed.import_wait_seconds' => 75]);
        $this->assertSame(75, $this->wait());
        config(['telesms.order_feed.import_wait_seconds' => 5]);
        $this->assertSame(30, $this->wait()); // floor: never at the insert
        config(['telesms.order_feed.import_wait_seconds' => 90]);

        $this->likha([$this->likhaRow()]);
        $this->macro([$this->macroRow('Ben Reyes', '9171234567')]);
        $jobs = Queue::pushed(SendOrderToTelesms::class);
        $this->assertCount(2, $jobs);
        foreach ($jobs as $job) {
            $this->assertTrue($job->backstop);
            $this->assertSame(now()->addSeconds(90)->getTimestamp(), $job->delay->getTimestamp());
        }

        $this->travel(89)->seconds();
        $this->dueSends();
        $this->assertSame([], $this->posts());
        $this->travel(1)->seconds();
        $this->dueSends();
        $this->assertCount(2, $this->posts());
        // The retry window is still 6 hours from the row's creation.
        $send = Queue::pushed(SendOrderToTelesms::class)->first(fn ($j) => !$j->backstop);
        $this->assertSame(MacroOutput::orderBy('id')->first()->created_at->copy()->addHours(6)->getTimestamp(), $send->until);
    }

    // S-320.2: exactly once.

    public function test_s_320_2_1_the_release_a_duplicate_release_the_sweep_a_reimport_and_the_recheck_make_one_post(): void
    {
        $this->likha([$this->likhaRow()]);
        $this->macro([$this->macroRow('Ben Reyes', '9171234567')]);
        $this->travel($this->wait())->seconds();
        $this->dueSends();
        $this->assertCount(2, $this->posts());

        // The same release job delivered again (a worker restart), the sweep long after, both imports reading the same rows
        // again, and the recheck command: none of them posts again.
        foreach (Queue::pushed(SendOrderToTelesms::class)->filter(fn ($j) => $j->backstop) as $job) $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
        $this->travel(TelesmsOrders::backstopSeconds() + 600)->seconds();
        Artisan::call('telesms:orders-resume');
        $this->assertSame(1, $this->likha([$this->likhaRow()])['updated']);
        $this->macro([$this->macroRow('Ben Reyes', '9171234567')]);
        Artisan::call('telesms:orders-recheck-skipped', ['--apply' => true]);
        $this->dueSends();

        $this->assertSame(2, MacroOutput::count());
        $this->assertCount(2, $this->posts());
        $this->assertSame(['sent', 'sent'], DB::table('macro_output_telesms')->orderBy('macro_output_id')->pluck('state')->all());
    }

    public function test_s_320_2_2_a_lost_release_job_is_released_once_by_the_sweep(): void
    {
        $this->likha([$this->likhaRow()]);
        $row = MacroOutput::sole();
        $this->done = Queue::pushed(SendOrderToTelesms::class)->map(fn ($j) => spl_object_id($j))->all(); // the release job is lost

        $this->travel(TelesmsOrders::backstopSeconds() + 60)->seconds();
        Artisan::call('telesms:orders-resume');
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));
        $this->travel(61)->seconds();
        Artisan::call('telesms:orders-resume');
        Artisan::call('telesms:orders-resume');
        $this->dueSends();

        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_320_2_3_a_retry_after_an_outage_is_the_only_resend_and_the_sweep_and_a_reimport_add_none(): void
    {
        $this->answers = [[503, []], [202, ['status' => 'accepted', 'id' => 7]]];
        $this->likha([$this->likhaRow()]);
        $this->travel($this->wait())->seconds();
        $released = [];
        foreach (Queue::pushed(SendOrderToTelesms::class) as $job) $this->done[] = spl_object_id($job);
        foreach (Queue::pushed(SendOrderToTelesms::class) as $job) $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class)); // the release
        foreach (Queue::pushed(SendOrderToTelesms::class) as $job) {
            if (in_array(spl_object_id($job), $this->done, true)) continue;
            $this->done[] = spl_object_id($job);
            $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
            if ($job->job->isReleased()) $released[] = $job;
        }
        $this->assertCount(1, $released); // TeleSMS did not answer: the job comes back
        $this->assertCount(1, $this->posts());

        $this->travel(TelesmsOrders::backstopSeconds() + 600)->seconds();
        Artisan::call('telesms:orders-resume');
        $this->likha([$this->likhaRow()]);
        $this->dueSends();
        $this->assertCount(1, $this->posts());

        $released[0]->withFakeQueueInteractions()->handle(app(TelesmsOrders::class)); // the retry
        $this->assertCount(2, $this->posts());
        $this->assertSame('sent', $this->state(MacroOutput::sole()));
    }

    // S-320.5: unchanged.

    public function test_s_320_5_2_a_page_that_is_off_sends_nothing_from_either_import_and_one_switched_off_while_waiting_is_page_off(): void
    {
        $this->turn(self::PAGE, 'off');
        $this->likha([$this->likhaRow()]);
        $this->macro([$this->macroRow('Ben Reyes', '9171234567')]);
        $this->travel($this->wait())->seconds();
        $this->dueSends();
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame(0, DB::table('macro_output_telesms')->count());

        $this->turn(self::PAGE, 'on');
        $this->likha([$this->likhaRow('09170000009', 'Cara Lim')]);
        $row = MacroOutput::orderByDesc('id')->first();
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));
        $this->turn(self::PAGE, 'off');
        $this->travel($this->wait())->seconds();
        $this->dueSends();

        $this->assertSame([], $this->posts());
        $this->assertSame('skipped:page_off', $this->state($row));
    }

    public function test_s_320_5_3_an_imported_row_shows_as_waiting_on_the_page_and_never_as_stuck(): void
    {
        $this->actingAs($this->user());
        $this->likha([$this->likhaRow()]);
        $this->macro([$this->macroRow('Ben Reyes', '9171234567')]);

        $res = $this->get('/order-encode/telesms')->assertOk();
        $this->assertSame([['day' => '2026-10-23', 'sent' => 0, 'skipped' => [], 'failed' => [], 'gave_up' => 0, 'waiting' => 2]], $res->viewData('byDay'));
        $this->assertSame([], $res->viewData('rows')->all());
    }

    public function test_s_320_5_1_an_encode_flow_row_keeps_the_five_minute_backstop(): void
    {
        $this->go($this->uploadGraph());
        $job = Queue::pushed(SendOrderToTelesms::class)->sole();
        $this->assertTrue($job->backstop);
        $this->assertSame(now()->addSeconds(TelesmsOrders::backstopSeconds())->getTimestamp(), $job->delay->getTimestamp());
        $this->assertSame(300, TelesmsOrders::backstopSeconds());
    }
}
