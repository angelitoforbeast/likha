<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\ImportLikhaFromGoogleSheet;
use App\Jobs\ImportMacroFromGoogleSheet;
use App\Jobs\SendOrderToTelesms;
use App\Models\MacroGsheetSetting;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Models\MacroOutput;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 314: ang dalawang import ng sheet (Likha "TO WEBSITE" at Macro) ay nagpapadala lang ng bagong row sa TeleSMS, hindi ng
 * row na na-update. Ang Likha import ay sa importRow (gaya ng ImportShadowTest); ang Macro import ay ang tunay na handle() na
 * may fake na sheet (ang sheets() ng job).
 */
class TelesmsImportsTest extends TelesmsTestCase
{
    private const SHEET = 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcd/edit';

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

    /** Ang raw na A..I ng TO WEBSITE ng Likha import. */
    private function likhaRow(string $name = 'Ana Cruz', string $date = '10:15 23-10-2026', string $phone = '09171234567'): array
    {
        return [$date, self::PAGE, $name, $phone, 'Hi po, order ko 2 pcs', "ITEM: GLOW SERUM\nQUANTITY: 2\nPRICE: ₱998", "- Province: Cebu\n- City: Cebu City", '998', ''];
    }

    private function likha(array $row, int $sheetRow = 12): string
    {
        $m = new \ReflectionMethod(ImportLikhaFromGoogleSheet::class, 'importRow');
        $m->setAccessible(true);

        return $m->invoke(new ImportLikhaFromGoogleSheet(1), $row, $sheetRow, 'likha-sheet');
    }

    /** Isang row ng Macro sheet, A..P (P = status ng import, blangko = hindi pa na-import; O ay kailangang may laman). */
    private function macroRow(string $fbName, string $phone, string $date = '10:15 23-10-2026', string $fullName = ''): array
    {
        return [$date, $fullName, $phone, 'Blk 5 Lot 3', 'Cebu', 'Cebu City', 'Lahug', 'Glow Serum', '998', self::PAGE,
            "FB NAME: {$fbName}\nHi po, order ko", "ITEM: GLOW SERUM\nPRICE: ₱998", 'cxd', '', 'OK', ''];
    }

    /** Ang tunay na handle() ng Macro import sa isang setting na ang sheet ay $rows. */
    private function macro(array $rows): void
    {
        $setting = MacroGsheetSetting::create(['gsheet_name' => 'Macro', 'sheet_url' => self::SHEET, 'sheet_range' => 'Orders!A2:P']);
        $run = MacroImportRun::create(['status' => 'queued', 'total_settings' => 1]);
        MacroImportRunItem::create(['run_id' => $run->id, 'setting_id' => $setting->id, 'status' => 'queued', 'sheet_url' => self::SHEET, 'sheet_range' => 'Orders!A2:P']);

        $values = new class($rows) {
            public array $written = [];

            public function __construct(private array $rows)
            {
            }

            public function get($id, $range)
            {
                return new ValueRange(['values' => $this->rows]);
            }

            public function batchUpdate($id, $body)
            {
                $this->written[] = $body;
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

        $this->assertSame('done', MacroImportRunItem::sole()->status, (string) MacroImportRunItem::sole()->message);
    }

    public function test_s_314_1_1_a_likha_import_insert_sends_the_new_row(): void
    {
        $this->assertSame('inserted', $this->likha($this->likhaRow()));

        $row = MacroOutput::sole();
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        $this->sendJobs();
        $body = $this->posts()[0]->data();
        $this->assertSame(['likha-mo-' . $row->id, 'Ana Cruz', '9171234567', '2026-10-23T10:15:00+08:00'], [$body['external_id'], $body['customer_name'], $body['customer_phone'], $body['ordered_at']]);
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_314_1_4_a_likha_import_that_rereads_an_existing_row_updates_it_and_sends_nothing(): void
    {
        $this->assertSame('inserted', $this->likha($this->likhaRow()));
        $this->sendJobs();

        $this->assertSame('updated', $this->likha($this->likhaRow(), 12));
        $this->assertSame('updated', $this->likha($this->likhaRow(), 12));

        // Spec 320: the insert's delayed release and the one send it released; the re-reads push nothing.
        Queue::assertPushed(SendOrderToTelesms::class, 2);
        $this->sendJobs();
        $this->assertCount(1, $this->posts());
    }

    public function test_s_314_1_1_a_macro_import_insert_sends_the_new_row(): void
    {
        $this->macro([$this->macroRow('Ben Reyes', '9171234567', '10:15 23-10-2026', 'Ben Reyes')]);

        $row = MacroOutput::sole();
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        $this->sendJobs();
        $body = $this->posts()[0]->data();
        $this->assertSame(['likha-mo-' . $row->id, 'Ben Reyes', 'Glow Serum', 998], [$body['external_id'], $body['customer_name'], $body['item'], $body['cod_amount']]);
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_314_1_3_the_macro_import_phone_is_normalised_when_sent_and_the_stored_row_is_not_changed(): void
    {
        $this->macro([$this->macroRow('Cara Lim', '+63 917-123-4567')]);

        $row = MacroOutput::sole();
        $this->sendJobs();
        $this->assertSame('9171234567', $this->posts()[0]->data()['customer_phone']);
        $this->assertSame('+63 917-123-4567', DB::table('macro_output')->where('id', $row->id)->value('PHONE NUMBER'));
        $this->assertSame('Cara Lim', $this->posts()[0]->data()['customer_name']); // walang FULL NAME: ang fb_name
    }

    public function test_s_314_1_4_a_macro_import_that_rereads_an_existing_row_sends_only_the_new_one(): void
    {
        $existing = MacroOutput::create(['TIMESTAMP' => '10:15 23-10-2026', 'PAGE' => self::PAGE, 'fb_name' => 'Dina Uy', 'FULL NAME' => 'Dina Uy', 'PHONE NUMBER' => '9170000001']);

        $this->macro([$this->macroRow('Dina Uy', '9170000001'), $this->macroRow('Eli Go', '9170000002')]);

        $this->assertSame(2, MacroOutput::count());
        $new = MacroOutput::where('fb_name', 'Eli Go')->sole();
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->rowId === (int) $new->id);
        $this->assertNull($this->state($existing));
    }

    public function test_s_314_2_3_an_old_or_pre_go_live_order_is_not_sent_from_either_import(): void
    {
        $this->assertSame('inserted', $this->likha($this->likhaRow('Fe Tan', '10:19 22-10-2026')));
        $this->macro([$this->macroRow('Gil Ong', '9170000003', '10:19 22-10-2026')]);
        config(['telesms.order_feed.since' => '2026-10-23T10:20:01+08:00']);
        $this->assertSame('inserted', $this->likha($this->likhaRow('Hana Sy'), 13));

        $this->assertSame(3, MacroOutput::count());
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame(0, DB::table('macro_output_telesms')->count());
    }

    public function test_s_314_2_1_a_page_that_is_off_sends_nothing_from_either_import(): void
    {
        $this->turn(self::PAGE, 'off');
        $this->assertSame('inserted', $this->likha($this->likhaRow()));
        $this->macro([$this->macroRow('Ivy Co', '9170000004')]);

        $this->assertSame(2, MacroOutput::count());
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame(0, DB::table('macro_output_telesms')->count());
    }

    public function test_s_316_3_3_a_likha_import_row_has_no_place_columns_and_sends_its_shop_details_lines(): void
    {
        $this->assertSame('inserted', $this->likha($this->likhaRow()));
        $row = MacroOutput::sole();
        $this->sendJobs();

        // Ang Likha import ay sumusulat ng shop_details lang (hindi SHOP DETAILS) at walang PROVINCE/CITY/BARANGAY/ADDRESS.
        $this->assertSame([
            'external_id' => 'likha-mo-' . $row->id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ana Cruz',
            'customer_phone' => '9171234567',
            'item' => '2 x GLOW SERUM',
            'cod_amount' => 998,
            'details' => ['ITEM' => 'GLOW SERUM', 'PRICE' => '₱998', 'QUANTITY' => '2'],
            'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $this->posts()[0]->data());
    }

    public function test_s_316_3_3_a_macro_import_row_sends_all_four_place_fields_and_its_shop_details_lines(): void
    {
        $this->macro([$this->macroRow('Ben Reyes', '9171234567', '10:15 23-10-2026', 'Ben Reyes')]);
        $row = MacroOutput::sole();
        $this->sendJobs();

        $this->assertSame([
            'external_id' => 'likha-mo-' . $row->id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ben Reyes',
            'customer_phone' => '9171234567',
            'item' => 'Glow Serum',
            'cod_amount' => 998,
            'province' => 'Cebu',
            'city' => 'Cebu City',
            'barangay' => 'Lahug',
            'address' => 'Blk 5 Lot 3',
            'details' => ['ITEM' => 'GLOW SERUM', 'PRICE' => '₱998'],
            'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $this->posts()[0]->data());
    }
}
