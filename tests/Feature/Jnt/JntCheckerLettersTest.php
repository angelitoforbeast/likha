<?php

namespace Tests\Feature\Jnt;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Services\Jnt\JntCheckerMatcher;
use App\Services\Jnt\JntCheckerRuns;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\BaseReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Feature\Jnt\Legacy\JntCheckerMatcherBefore344;

/**
 * Spec 344: the J&T checker matches letters such as Ñ in capitals and small letters, without moving any
 * match today's rule makes (JntCheckerMatcherBefore344, a copy of the matcher in e93c7d86) and without
 * assigning a waybill when the choice isn't clear.
 *
 * Except for the whole-way and large-upload tests, the rows reach the matcher through RowsReader instead of
 * an .xlsx file, because a real .xlsx can't hold invalid UTF-8. The rest of run() is the real code.
 */
class JntCheckerLettersTest extends AuthTestCase
{
    private const HOST = 'http://likha.test';
    private const DATE = '2026-11-05';
    private const HEADER = ['Waybill No', 'Sender Name', 'Receiver Name', 'Receiver Cellphone', 'Item Name', 'COD', 'Order Status', 'Total Shipping Cost'];
    private const NOT_FOUND = '❌ Not Found in Mapping';

    /** Ã‘: a capital Ñ saved or read with the wrong encoding. */
    private const BROKEN = "\u{C3}\u{2018}";

    private const PHONE = '09170000001';

    private static int $waybills = 0;

    private string $tmp;

    /** Everything the screen gets from the last check(). */
    private array $data = [];

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', [
            '--path' => [
                'database/migrations/2025_07_30_233344_create_page_sender_mappings_table.php',
                'database/migrations/2025_12_13_222911_add_unique_sender_name_to_page_sender_mappings.php',
                'database/migrations/2026_04_10_000001_add_item_name_to_page_sender_mappings.php',
                'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
                'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php',
            ],
            '--realpath' => false,
        ]);

        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            foreach (['PAGE', 'FULL NAME', 'PHONE NUMBER', 'ITEM_NAME', 'COD', 'TIMESTAMP', 'STATUS', 'waybill'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
        });

        // The MySQL functions the date filter uses, for the test's sqlite.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('RIGHT', fn ($s, $n) => $s === null ? null : substr((string) $s, -((int) $n)), 2);
        $pdo->sqliteCreateFunction('STR_TO_DATE', function ($s, $fmt) {
            $d = \DateTime::createFromFormat('!d-m-Y', (string) $s);

            return $d ? $d->format('Y-m-d') : null;
        }, 2);

        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jnt344_' . uniqid();
        @mkdir($this->tmp . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'app', 0775, true);
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'rows.xlsx', 'RowsReader gives the rows');
        $this->app->useStoragePath($this->tmp . DIRECTORY_SEPARATOR . 'storage');

        $this->withoutMiddleware(AllowedIpMiddleware::class);
    }

    protected function tearDown(): void
    {
        IOFactory::registerReader('Xlsx', XlsxReader::class);
        RowsReader::$rows = [];
        $this->rrmdir($this->tmp);
        parent::tearDown();
    }

    // ================================================================
    // S-344.1: capital and small letters are the same
    // ================================================================

    public function test_S_344_1_1_a_name_that_differs_only_in_capital_or_small_letters_is_matched(): void
    {
        $pairs = [
            ['ANA PIÑA', 'Ana Piña'], ['Ana Piña', 'ANA PIÑA'], ['ANA PIÑA', 'ANA PIñA'],
            ['JOSÉ', 'José'], ['ÀÈÌÒÙ ÂÊÎÔÛ', 'àèìòù âêîôû'], ['ÄËÏÖÜ ÃÕ ÇŠŽ', 'äëïöü ãõ çšž'],
            ['ΟΔΟΣ', 'οδοσ'], ['ИВАН', 'Иван'],
        ];
        foreach ($pairs as [$excel, $order]) {
            $this->assertSame([1 => 1], $this->check([$this->row($excel)], [$this->order($order)]), "{$excel} / {$order}");
            $this->assertSame([$excel, $order],
                [$this->data['results'][0]['receiver_name'], $this->data['results'][0]['macro_full_name']], 'both names are shown as written');
            $this->assertSame([1, 0, 0, 1, true], [$this->data['matchedCount'], $this->data['notMatchedCount'],
                $this->data['notInExcelCount'], $this->data['updatableCount'], $this->data['perfectMatch']]);
            $this->assertSame([], $this->data['notInExcelRows']);
        }
    }

    public function test_S_344_1_2_an_item_page_or_sender_that_differs_only_in_capital_or_small_letters_is_matched(): void
    {
        foreach (['Ana Cruz', ''] as $name) { // '' = a row without a receiver name
            // the item
            $this->assertSame([1 => 1], $this->check([$this->row($name, item: 'CRÈME JALAPEÑO')], [$this->order('Ana Cruz', item: 'Crème Jalapeño')]));
            $this->assertSame('CRÈME JALAPEÑO', $this->data['results'][0]['item'], 'the item is shown as written');

            // the page on the mapping and the page on the order
            $this->assertSame([1 => 1], $this->check([$this->row($name)], [$this->order('Ana Cruz', page: 'TIENDA SEÑORA')],
                [['Shop Sender', 'Tienda Señora']]));
            $this->assertSame('Tienda Señora', $this->data['results'][0]['page'], 'the page is shown as it is in the mapping');

            // the sender
            $this->assertSame([1 => 1], $this->check([$this->row($name, sender: 'SEÑORA SHOP')], [$this->order('Ana Cruz')],
                [['Señora Shop', 'Shop']]));
            $this->assertSame(['SEÑORA SHOP', 'Shop', 0], [$this->data['results'][0]['sender'], $this->data['results'][0]['page'],
                $this->data['mappingMissingCount']]);
        }

        // all four at once
        $this->assertSame([1 => 1], $this->check(
            [$this->row('ANA PIÑA', item: 'JALAPEÑO', sender: 'SEÑORA SHOP')],
            [$this->order('Ana Piña', item: 'Jalapeño', page: 'TIENDA SEÑORA')],
            [['Señora Shop', 'Tienda Señora']]
        ));
    }

    public function test_S_344_1_3_two_spellings_of_one_name_dont_make_the_phone_shared_for_other_rows(): void
    {
        $rows = [$this->row('ANA PIÑA'), $this->row('', item: 'Lotion')];
        $orders = [$this->order('Ana Piña'), $this->order('Ana Piña', item: 'Lotion')];

        $this->assertSame([1 => 1, 2 => 2], $this->check($rows, $orders));

        // a second person on the phone: the row without a name is unclear again, and the name still decides the other
        $this->assertSame([1 => 1, 2 => null], $this->check($rows, array_merge($orders, [$this->order('Ben Cruz', item: 'Cream')])));
    }

    // ================================================================
    // S-344.2: Ã‘ is Ñ
    // ================================================================

    public function test_S_344_2_1_a_broken_capital_is_the_same_as_the_real_letter_and_is_shown_as_written(): void
    {
        $broken = 'PI' . self::BROKEN . 'A';
        $shown = fn (string $text) => str_replace('Ã±', 'ñ', $text); // today's repair also changes what's shown
        foreach (['PIÑA', 'Piña', 'PiÃ±a'] as $real) {
            foreach ([[$broken, $real], [$real, $broken]] as [$excel, $order]) {
                $this->assertSame([1 => 1], $this->check([$this->row($excel)], [$this->order($order)]), "name {$excel} / {$order}");
                $this->assertSame([$shown($excel), $shown($order)],
                    [$this->data['results'][0]['receiver_name'], $this->data['results'][0]['macro_full_name']]);

                $this->assertSame([1 => 1], $this->check([$this->row('Ana', item: $excel)], [$this->order('Ana', item: $order)]), "item {$excel} / {$order}");
                $this->assertSame($shown($excel), $this->data['results'][0]['item']);

                $this->assertSame([1 => 1], $this->check([$this->row('Ana')], [$this->order('Ana', page: $order)], [['Shop Sender', $excel]]), "page {$excel} / {$order}");
                $this->assertSame($shown($excel), $this->data['results'][0]['page']);

                $this->assertSame([1 => 1], $this->check([$this->row('Ana', sender: $excel)], [$this->order('Ana')], [[$order, 'Shop']]), "sender {$excel} / {$order}");
                $this->assertSame($shown($excel), $this->data['results'][0]['sender']);
            }
        }

        // a waybill is never repaired
        $this->assertSame([1 => 1], $this->check([$this->row('Ana', waybill: 'WB' . self::BROKEN)], [$this->order('Ana')]));
        $this->assertSame([['id' => 1, 'waybill' => 'WB' . self::BROKEN]], $this->data['updatable']);
    }

    // ================================================================
    // S-344.3: letters are never removed or swapped
    // ================================================================

    public function test_S_344_3_1_different_letters_question_marks_emoji_and_symbols_never_match(): void
    {
        $pairs = [
            ['Pina', 'Piña'], ['PINA', 'PIÑA'], ['PINA', 'Piña'], ['PIÑA', 'Pina'],
            ['JOSE', 'JOSÉ'], ['Jose', 'JOSÉ'], ['JOSÈ', 'José'],
            ['PI?A', 'Piña'], ['PIÑA', 'Pi?a'], ['PIA', 'Piña'], ['PIÑA', 'Pia'],
            ['ANA ? É', 'Ana ñ é'], ['ANA Ñ É', 'Ana ? é'], ['ANA?É', 'Anaé'],
            ['ANA😀É', 'Anaé'], ['ANA 😀 É', 'Ana 😁 é'], ['ANAÉ', 'Anaé♥'], ['ANA ♥ É', 'Ana ★ é'],
            ["PIN\u{303}A", 'Piña'],       // an N and a separate tilde: no Unicode normalization
            ['İAN', 'ian'], ['İAN', 'IAN'], ['ıan', 'IAN'],
            ["\u{212A}IM É", 'Kim é'],     // the Kelvin sign, not a K
            ["\u{212B}SA", 'Åsa'],         // the Angstrom sign, not an Å
            ['STRASSE É', 'straße é'],
            ["\u{24B6} É", "\u{24D0} é"],  // Ⓐ and ⓐ are symbols
        ];
        foreach ($pairs as [$excel, $order]) {
            $this->assertSame([1 => null], $this->check([$this->row($excel)], [$this->order($order)]), "name {$excel} / {$order}");
            $this->assertSame([1 => null], $this->check([$this->row('Ana', item: $excel)], [$this->order('Ana', item: $order)]), "item {$excel} / {$order}");
            $this->assertSame([1 => null], $this->check([$this->row('Ana')], [$this->order('Ana', page: $order)], [['Shop Sender', $excel]]), "page {$excel} / {$order}");
            $this->assertSame([1 => null], $this->check([$this->row('Ana', sender: $excel)], [$this->order('Ana')], [[$order, 'Shop']]), "sender {$excel} / {$order}");
            $this->assertSame(self::NOT_FOUND, $this->data['results'][0]['page']);
        }

        // the same "?", emoji and symbols do match next to a letter in capitals and small letters
        foreach ([['ANA ? É', 'Ana ? é'], ['ANA 😀 É', 'Ana 😀 é'], ['ANA ♥ É', 'Ana ♥ é']] as [$excel, $order]) {
            $this->assertSame([1 => 1], $this->check([$this->row($excel)], [$this->order($order)]), "{$excel} / {$order}");
        }
    }

    public function test_S_344_3_2_two_real_people_on_one_phone_still_need_their_own_name(): void
    {
        // Ana Piña and Ana Pina share the phone; each only gets her own order
        $this->assertSame([1 => 2, 2 => 1], $this->check(
            [$this->row('ANA PIÑA'), $this->row('ANA PINA')],
            [$this->order('Ana Pina'), $this->order('Ana Piña')]
        ));

        // only one of the orders is here: the other person's row doesn't get it
        $this->assertSame([1 => null], $this->check([$this->row('ANA PIÑA')], [$this->order('Ana Pina')]));
        $this->assertSame([1 => null], $this->check([$this->row('ANA PINA')], [$this->order('Ana Piña')]));

        // the row and the order have different names
        $order = $this->order('Ana', item: 'Jalapeño');
        $this->assertSame([1 => null], $this->check([$this->row('BEN', item: 'JALAPEÑO')], [$order]));

        // the second person is only known from another item, on an order or on another row
        $row = $this->row('', item: 'JALAPEÑO');
        $this->assertSame([1 => 1], $this->check([$row], [$order]), 'one person: no name needed');
        $this->assertSame([1 => null], $this->check([$row], [$order, $this->order('Ben')]));
        $this->assertSame([1 => null, 2 => null], $this->check([$row, $this->row('Ben', sender: 'Unknown')], [$order]));
    }

    public function test_S_344_3_3_only_a_capital_and_its_small_letter_become_the_same(): void
    {
        $anyCase = (new \ReflectionMethod(JntCheckerMatcher::class, 'anyCase'))->getClosure(new JntCheckerMatcher());

        $from = [];
        for ($code = 0x80; $code <= 0x10FFFF; $code++) {
            if ($code === 0xD800) $code = 0xE000; // surrogates aren't characters
            $letter = mb_chr($code, 'UTF-8');
            $small = $anyCase($letter);
            if ($small === $letter) continue;

            $this->assertArrayNotHasKey($small, $from, "two different characters become {$small}");
            $from[$small] = $letter;
            $this->assertSame([$small, $letter], [mb_convert_case($letter, MB_CASE_LOWER_SIMPLE, 'UTF-8'),
                mb_convert_case($small, MB_CASE_UPPER_SIMPLE, 'UTF-8')], "{$letter} and {$small} are a pair both ways");
            $this->assertSame($small, $anyCase($small), "{$small} stays the same");
            $this->assertGreaterThan(1, strlen($small), "{$letter} never becomes an A-Z letter");
        }
        foreach (['ñ' => 'Ñ', 'é' => 'É', 'ü' => 'Ü', 'ç' => 'Ç', 'я' => 'Я'] as $small => $letter) {
            $this->assertSame($letter, $from[$small] ?? null);
        }
        $this->assertGreaterThan(1000, count($from));

        // the matcher has already made A-Z small here, and nothing else changes
        $this->assertSame("a?z |.-_'\" 0", $anyCase("a?z |.-_'\" 0"));
    }

    // ================================================================
    // S-344.4: invalid UTF-8 is compared as it is today
    // ================================================================

    public function test_S_344_4_1_invalid_bytes_never_become_the_same_text(): void
    {
        $different = [
            ["PI\xD1A", "Pi\xF1a"],           // Ñ and ñ in Latin-1
            ["PI\xD1A", 'Piña'], ['PIÑA', "Pi\xF1a"], ["PI\xD1A", 'Pi?a'], ['PI?A', "Pi\xF1a"],
            ["PI\xFFA", "Pi\xFEa"], ["PI\xC3", "Pi\xC2"],
            ["PIÑA \xF1", "piña \xF1"],       // today's rule sees two texts, so it stays two texts
            [self::BROKEN . " \xF1", "ñ \xF1"],
            ["\xED\xA0\x80", "\xED\xA0\x81"], // surrogates aren't valid UTF-8
        ];
        foreach ($different as [$excel, $order]) {
            $label = bin2hex($excel) . ' / ' . bin2hex($order);
            $this->assertSame([1 => null], $this->check([$this->row($excel)], [$this->order($order)]), "name {$label}");
            $this->assertSame([1 => null], $this->check([$this->row('Ana', item: $excel)], [$this->order('Ana', item: $order)]), "item {$label}");
            $this->assertSame([1 => null], $this->check([$this->row('Ana')], [$this->order('Ana', page: $order)], [['Shop Sender', $excel]]), "page {$label}");
            $this->assertSame([1 => null], $this->check([$this->row('Ana', sender: $excel)], [$this->order('Ana')], [[$order, 'Shop']]), "sender {$label}");
        }

        // the same invalid bytes match as today, with A-Z in capitals and small letters
        $this->assertSame([1 => 1], $this->check([$this->row("PI\xD1A", item: "SOAP \xFF")], [$this->order("Pi\xD1a", item: "Soap \xFF")]));
        // only the invalid text is left as it is: the other texts still use the new rule
        $this->assertSame([1 => 1], $this->check([$this->row('ANA PIÑA', item: "SOAP \xFF")], [$this->order('Ana Piña', item: "Soap \xFF")]));
        $this->assertSame([1 => 1], $this->check([$this->row("Ana \xFF", item: 'JALAPEÑO')], [$this->order("ANA \xFF", item: 'Jalapeño')]));
    }

    // ================================================================
    // S-344.5: sender names
    // ================================================================

    public function test_S_344_5_1_a_sender_todays_rule_finds_keeps_its_page(): void
    {
        $senders = [['SEÑORA SHOP', 'Page Big'], ['Señora Shop', 'Page Small']];
        $orders = [$this->order('Ana', page: 'Page Big'), $this->order('Ana', page: 'Page Small')];

        foreach ([$senders, array_reverse($senders)] as $mapping) {
            $this->assertSame([1 => 1], $this->check([$this->row('Ana', sender: 'seÑora shop')], $orders, $mapping));
            $this->assertSame('Page Big', $this->data['results'][0]['page']);
            $this->assertSame([1 => 2], $this->check([$this->row('Ana', sender: 'SEñORA SHOP')], $orders, $mapping));
            $this->assertSame('Page Small', $this->data['results'][0]['page']);
        }

        // two spellings of one page: today's page is also shown as today, not with the new rule's spelling
        $senders = [['SEÑORA SHOP', 'PÁGINA UNO'], ['Señora Shop', 'Página Uno']];
        foreach ([$senders, array_reverse($senders)] as $mapping) {
            $this->check([$this->row('Ana', sender: 'SEñORA SHOP')], [$this->order('Ana', page: 'Página Uno')], $mapping);
            $this->assertSame('Página Uno', $this->data['results'][0]['page']);
        }
    }

    public function test_S_344_5_2_spellings_that_lead_to_different_pages_leave_the_sender_unmatched(): void
    {
        $cases = [
            'two spellings' => [['TIENDA ÑÉ', 'Page One'], ['Tienda ñÉ', 'Page Two']],
            // today's lookup keeps only the last of two names that differ in A-Z; the other one still counts
            'a name that today\'s lookup drops' => [['Tienda ñÉ', 'Page One'], ['TIENDA ñÉ', 'Page Two']],
            'a blank page' => [['TIENDA ÑÉ', 'Page One'], ['Tienda ñÉ', '']],
            'a broken letter' => [['TIENDA ' . self::BROKEN . 'É', 'Page One'], ['Tienda ñÉ', 'Page Two']],
            'pages that PHP would compare as the same number' => [['TIENDA ÑÉ', '10'], ['Tienda ñÉ', '1e1']],
        ];
        foreach ($cases as $label => $senders) {
            $orders = [$this->order('Ana', page: $senders[0][1]), $this->order('Ana', page: $senders[1][1])];
            foreach ([$senders, array_reverse($senders)] as $mapping) {
                $this->assertSame([1 => null], $this->check([$this->row('Ana', sender: 'tienda ñé')], $orders, $mapping), $label);
                $this->assertSame([self::NOT_FOUND, 1], [$this->data['results'][0]['page'], $this->data['mappingMissingCount']], $label);
            }
        }

        // today's lookup finds a blank page, so it finds nothing; the spellings still disagree
        $this->assertSame([1 => null], $this->check([$this->row('Ana', sender: 'tienda ñ')], [$this->order('Ana', page: 'Page One')],
            [['Tienda ñ', ''], ['TIENDA Ñ', 'Page One']]));
    }

    public function test_S_344_5_3_spellings_that_lead_to_one_page_are_found_whatever_the_order_of_the_rows(): void
    {
        $senders = [['TIENDA ÑÉ', 'PÁGINA UNO'], ['Tienda ñÉ', 'Página Uno'], ['tienda Ñé', 'Página uno']];
        $orders = [$this->order('Ana', page: 'págINA uno')];
        $shown = [];
        foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $turn) {
            $mapping = array_map(fn ($i) => $senders[$i], $turn);
            $this->assertSame([1 => 1], $this->check([$this->row('Ana', sender: 'tienda ñé')], $orders, $mapping));
            $shown[] = $this->data['results'][0]['page'];
            $this->assertSame(0, $this->data['mappingMissingCount']);
        }
        $this->assertSame(['PÁGINA UNO'], array_values(array_unique($shown)), 'the same page is shown every time');
    }

    public function test_S_344_5_4_a_row_found_only_by_the_new_rule_never_takes_an_order_from_todays_match(): void
    {
        $senders = [['Señora Shop', 'Shop'], ['Shop Sender', 'Shop']];
        $rows = [$this->row('Ana', sender: 'SEÑORA SHOP'), $this->row('Ana')];

        $this->assertSame([1 => null, 2 => 1], $this->check($rows, [$this->order('Ana')], $senders));
        // one more of the same order: nothing says which waybill is whose, so only today's match stays
        $this->assertSame([1 => null, 2 => 1], $this->check($rows, [$this->order('Ana'), $this->order('Ana')], $senders));
    }

    // ================================================================
    // S-344.6: today's matches stay, and a new one is only made when it's clear
    // ================================================================

    public function test_S_344_6_1_nothing_is_assigned_when_the_choice_isnt_clear(): void
    {
        $cases = [
            'one row, two spellings on the orders' => [['ANA PIÑÉ'], ['Ana Piñé', 'Ana PiñÉ']],
            'one row, two of the same order' => [['ANA PIÑA'], ['Ana Piña', 'Ana Piña']],
            'two waybills, one order' => [['ANA PIÑA', 'ANA PIÑA'], ['Ana Piña']],
            'two spellings on the rows, one order' => [['ANA PIÑÉ', 'Ana PIñÉ'], ['Ana Piñé']],
            'two waybills, two of the same order' => [['ANA PIÑA', 'ANA PIÑA'], ['Ana Piña', 'Ana Piña']],
            'three waybills, two orders' => [['ANA PIÑA', 'ANA PIÑA', 'ANA PIÑA'], ['Ana Piña', 'Ana Piña']],
        ];
        foreach ($cases as $label => [$excel, $names]) {
            $none = array_fill(1, count($excel), null);
            $rows = array_map(fn ($n) => $this->row($n), $excel);
            $orders = array_map(fn ($n) => $this->order($n), $names);
            $this->assertSame($none, $this->check($rows, $orders), "{$label}, one person");
            $this->assertSame([], $this->data['updatable']);
            $this->assertSame($none, $this->check($rows, array_merge($orders, [$this->order('Ben Cruz', item: 'Cream')])), "{$label}, a shared phone");

            // the same spellings in the item, where today's rule needs no name
            $rows = array_map(fn ($n) => $this->row('Ana', item: $n), $excel);
            $orders = array_map(fn ($n) => $this->order('Ana', item: $n), $names);
            $this->assertSame($none, $this->check($rows, $orders), "{$label}, in the item");
        }

        // one person, and a row or an order without a name could be theirs too
        $this->assertSame([1 => null, 2 => null], $this->check([$this->row('ANA PIÑA'), $this->row('')], [$this->order('Ana Piña')]));
        $this->assertSame([1 => null], $this->check([$this->row('ANA PIÑA')], [$this->order('Ana Piña'), $this->order('')]));
        // two rows without a waybill aren't known to be one parcel
        $this->assertSame([1 => null, 2 => null], $this->check(
            [$this->row('ANA PIÑA', waybill: ''), $this->row('ANA PIÑA', waybill: '')], [$this->order('Ana Piña')]));
        // two waybills that PHP would compare as the same number are two parcels
        $this->assertSame([1 => null, 2 => null], $this->check(
            [$this->row('ANA PIÑA', waybill: '100'), $this->row('ANA PIÑA', waybill: '1e2')], [$this->order('Ana Piña')]));
    }

    public function test_S_344_6_1_what_isnt_part_of_the_choice_doesnt_make_it_unclear(): void
    {
        // an order with another COD, phone or item
        $this->assertSame([1 => 1], $this->check([$this->row('ANA PIÑA')], [
            $this->order('Ana Piña'), $this->order('Ana Piña', cod: '499'),
            $this->order('Ana Piña', phone: '09170000002'), $this->order('Ana Piña', item: 'Cream'),
        ]));
        // a cancelled row
        $this->assertSame([2 => 1], $this->check(
            [$this->row('ANA PIÑA', status: 'Cancel Order'), $this->row('ANA PIÑA')], [$this->order('Ana Piña')]));
        // on a shared phone, an order without a name can't be chosen
        $this->assertSame([1 => 1], $this->check([$this->row('ANA PIÑA')],
            [$this->order('Ana Piña'), $this->order(''), $this->order('Ben Cruz')]));
    }

    public function test_S_344_6_2_todays_match_stays_and_what_is_left_over_isnt_given_out(): void
    {
        $cases = [
            // [on the rows, on the orders, today's matches]
            'the exact row comes second' => [['ANA PIÑA', 'Ana Piña'], ['Ana Piña'], [1 => null, 2 => 1]],
            'another spelling of the row' => [['Ana Piña', 'ANA PIÑA'], ['Ana Piña', 'Ana Piña'], [1 => 1, 2 => null]],
            'another spelling of the order' => [['Ana Piña', 'Ana Piña'], ['Ana Piña', 'ANA PIÑA'], [1 => 1, 2 => null]],
            'the order with another spelling comes first' => [['Ana Piña', 'Ana Piña'], ['ANA PIÑA', 'Ana Piña'], [1 => 2, 2 => null]],
            'only an order is left over' => [['Ana Piña'], ['ANA PIÑA', 'Ana Piña'], [1 => 2]],
            'one row and one order are left over' => [['Ana PIÑÉ', 'ANA piñÉ'], ['Ana PIÑÉ', 'ana piñé'], [1 => 1, 2 => null]],
        ];
        foreach ($cases as $label => [$excel, $names, $today]) {
            $byName = [array_map(fn ($n) => $this->row($n), $excel), array_map(fn ($n) => $this->order($n), $names)];
            $byItem = [array_map(fn ($n) => $this->row('Ana', item: $n), $excel), array_map(fn ($n) => $this->order('Ana', item: $n), $names)];
            foreach (['in the name' => $byName, 'in the item' => $byItem] as $where => [$rows, $orders]) {
                $this->assertSame($today, $this->check($rows, $orders, matcher: JntCheckerMatcherBefore344::class), "{$label}, {$where}: today");
                $this->assertSame($today, $this->check($rows, $orders), "{$label}, {$where}");
            }
        }

        // the same waybill again, with another spelling: one parcel never gets two orders
        $this->assertSame([1 => 1, 2 => null], $this->check(
            [$this->row('Ana Piña', waybill: 'WB1'), $this->row('ANA PIÑA', waybill: 'WB1')],
            [$this->order('Ana Piña'), $this->order('Ana Piña')]
        ));
    }

    public function test_S_344_6_3_the_same_row_twice_gets_one_order_once(): void
    {
        $row = $this->row('ANA PIÑA', waybill: 'WB1');

        $this->assertSame([1 => 1, 2 => null], $this->check([$row, $row], [$this->order('Ana Piña')]));
        $this->assertSame([['id' => 1, 'waybill' => 'WB1']], $this->data['updatable']);

        // with two orders, nothing says which one the parcel is
        $this->assertSame([1 => null, 2 => null], $this->check([$row, $row], [$this->order('Ana Piña'), $this->order('Ana Piña')]));
    }

    public function test_S_344_6_4_without_a_phone_the_new_rule_needs_the_same_name(): void
    {
        foreach (['', 'none', '0'] as $phone) {
            $order = $this->order('Ana Piña', item: 'Jalapeño', phone: $phone);
            foreach (['BEN CRUZ', 'ANA PINA', ''] as $name) {
                $this->assertSame([1 => null], $this->check([$this->row($name, item: 'JALAPEÑO', phone: $phone)], [$order]), "'{$phone}', {$name}");
            }
            $this->assertSame([1 => 1], $this->check([$this->row('ANA PIÑA', item: 'JALAPEÑO', phone: $phone)], [$order]), "'{$phone}'");
            $this->assertSame([1 => null], $this->check([$this->row('', item: 'JALAPEÑO', phone: $phone)],
                [$this->order('', item: 'Jalapeño', phone: $phone)]), "'{$phone}', no names");
        }
    }

    public function test_S_344_6_5_a_bar_in_a_page_or_item_never_uses_an_order_twice_or_moves_a_match(): void
    {
        $senders = [['Shop Sender', 'S'], ['Bar Sender', 'S|' . self::PHONE . '|X']];
        $barItem = 'X|09170000002|Y';
        $barOrder = $this->order('Ana', page: 'S|' . self::PHONE . '|X', phone: '09170000002', item: 'Y');

        // today's key is the same for both rows and the order: the first row gets it, once
        $rows = [$this->row('Ana', item: $barItem), $this->row('Ana', sender: 'Bar Sender', phone: '09170000002', item: 'Y')];
        foreach ([JntCheckerMatcherBefore344::class, JntCheckerMatcher::class] as $matcher) {
            $this->assertSame([1 => 1, 2 => null], $this->check($rows, [$barOrder], $senders, $matcher), $matcher);
        }

        // today's match stays on the first order, and doesn't move to the one with the real page and phone
        $rows = [$this->row('Ana', item: $barItem), $this->row('Ana', item: 'Other')];
        $orders = [$barOrder, $this->order('Ana', page: 'S', item: $barItem)];
        foreach ([JntCheckerMatcherBefore344::class, JntCheckerMatcher::class] as $matcher) {
            $this->assertSame([1 => 1, 2 => null], $this->check($rows, $orders, $senders, $matcher), $matcher);
        }

        // an order that today's rule used through the bars still counts, so one of two orders isn't a clear choice
        $rows = [$this->row('Ana', item: 'X|09170000002|éñ'), $this->row('Ana', sender: 'Bar Sender', phone: '09170000002', item: 'ÉÑ')];
        $orders = [['ITEM_NAME' => 'éñ'] + $barOrder, ['ITEM_NAME' => 'Éñ'] + $barOrder];
        foreach ([JntCheckerMatcherBefore344::class, JntCheckerMatcher::class] as $matcher) {
            $this->assertSame([1 => 1, 2 => null], $this->check($rows, $orders, $senders, $matcher), $matcher);
        }

        // the new rule never joins a row and an order with different phones, even when the bars line up
        $this->assertSame([1 => null, 2 => null], $this->check(
            [$this->row('Ana', item: 'X|09170000002|É'), $this->row('Ana', item: 'Other', phone: '09170000002')],
            [$this->order('Ana', page: 'S|' . self::PHONE . '|X', phone: '09170000002', item: 'é')],
            $senders
        ));
    }

    /**
     * Random uploads through the copy of the base matcher and the new one. The base's result is the starting
     * point; allowedNewMatches(), which shares no code with the matcher, says exactly which matches may be added.
     * JNT344_UPLOADS sets how many uploads, and JNT344_SEED where the random numbers start.
     */
    public function test_S_344_6_6_random_uploads_only_add_matches_that_are_allowed_and_explained(): void
    {
        $uploads = (int) (getenv('JNT344_UPLOADS') ?: 1500);
        $seed = (int) (getenv('JNT344_SEED') ?: 344);
        $count = array_fill_keys(['rows', 'cancelled rows', 'orders', 'today\'s matches', 'changed', 'removed', 'new matches',
            'uploads with a new match', 'unmatched with the new matcher', 'left out because unclear'], 0);
        $why = [];

        for ($u = 0; $u < $uploads; $u++) {
            $label = "seed {$seed}, upload {$u}";
            [$rows, $orders, $senders] = $this->randomUpload(new Randomizer(new Mt19937($seed * 1000003 + $u)));

            $before = $this->check($rows, $orders, $senders, JntCheckerMatcherBefore344::class);
            $beforeData = $this->data;
            $after = $this->check($rows, $orders, $senders);
            $afterData = $this->data;

            foreach ($before as $n => $id) {
                if ($id === null) continue;
                $count['today\'s matches']++;
                if ($after[$n] === null) $count['removed']++;
                elseif ($after[$n] !== $id) $count['changed']++;
            }
            $this->assertSame([0, 0], [$count['changed'], $count['removed']], "a match today's rule makes was changed or removed, {$label}");

            [$allowed, $reasons, $unclear] = $this->allowedNewMatches($rows, $orders, $senders, $before);
            $this->assertSame(array_replace($before, $allowed), $after, $label);

            $ids = array_filter($after, fn ($id) => $id !== null);
            $this->assertSame(count($ids), count(array_unique($ids)), "an order was used twice, {$label}");
            $this->assertSameExceptForNewMatches($beforeData, $afterData, $allowed, $label);

            foreach ($reasons as $n => $list) {
                $this->assertNotSame([], $list, "the new match of row {$n} isn't explained, {$label}");
                foreach ($list as $reason) $why[$reason] = ($why[$reason] ?? 0) + 1;
            }
            $count['rows'] += count($before);
            $count['cancelled rows'] += count($rows) - count($before);
            $count['orders'] += count($orders);
            $count['new matches'] += count($allowed);
            $count['uploads with a new match'] += $allowed ? 1 : 0;
            $count['unmatched with the new matcher'] += count($after) - count($ids);
            $count['left out because unclear'] += $unclear;
        }

        ksort($why);
        fwrite(STDOUT, "\n[344 random] seed {$seed}, {$uploads} uploads: " . json_encode($count)
            . "\n[344 random] why today's rule left out the new matches (one can have several reasons): " . json_encode($why) . "\n");
        if ($uploads >= 1000) {
            $this->assertGreaterThan(200, $count['new matches']);
            $this->assertGreaterThan(200, $count['left out because unclear']);
            $this->assertSame(['item', 'name', 'page', 'phone no longer shared', 'sender'], array_keys($why), 'every kind of new match came up');
        }
    }

    // ================================================================
    // S-344.7: from the upload to the saved waybill
    // ================================================================

    public function test_S_344_7_1_the_whole_way_from_the_upload_to_the_saved_waybill(): void
    {
        $this->actingAs($this->user('Data Encoder'));
        $broken = 'ANA PI' . self::BROKEN . 'A';
        $this->seedTables([
            1 => $this->order('Ana Piña'),
            2 => $this->order('Ana Pina', phone: '09170000002'),                      // not Ana Piña
            3 => $this->order('Maria Nuñez', phone: '09170000003'),                   // shares the phone with 4
            4 => $this->order('Jose Nuñez', phone: '09170000003'),
            5 => $this->order('Eva Lim', phone: '09170000004', item: 'Jalapeño'),     // the item differs
            6 => $this->order('Carl Ong', phone: '09170000005', page: 'TIENDA É'),    // the sender and the page differ
            7 => $this->order('Dan Uy', phone: '09170000006'),                        // today's match
            8 => $this->order('Fe Peña', phone: '09170000007'),                       // two of the same order: unclear
            9 => $this->order('Fe Peña', phone: '09170000007'),
            10 => $this->order($broken, phone: '09170000008'),                        // a broken letter on the order
            11 => ['STATUS' => 'CANCEL'] + $this->order('Ana Piña'),                  // not PROCEED
            12 => ['TIMESTAMP' => '10:00:00 09-11-2026'] + $this->order('Ana Piña'),  // another date
        ], [['Shop Sender', 'Shop'], ['Tienda Ñ', 'Tienda é']]);
        $table = fn () => DB::table('macro_output')->orderBy('id')->get()->map(fn ($o) => (array) $o)->all();
        $before = $table();

        $file = $this->xlsx('jnt.xlsx', array_map('array_values', [
            $this->row('ANA PIÑA', 'WB-ANA'),
            $this->row('ANA PIÑA', 'WB-PINA', '09170000002'),
            $this->row('JOSE NUÑEZ', 'WB-JOSE', '09170000003'),
            $this->row('MARIA NUÑEZ', 'WB-MARIA', '639170000003'),
            $this->row('EVA LIM', 'WB-EVA', '9170000004', 'JALAPEÑO', cod: '₱299.00'),
            $this->row('CARL ONG', 'WB-CARL', '09170000005', sender: 'TIENDA ñ'),
            $this->row('DAN UY', 'WB-DAN', '09170000006'),
            $this->row('FE PEÑA', 'WB-FE', '09170000007'),
            $this->row('Ana Piña', 'WB-BROKEN', '09170000008'),
            $this->row('ANA PIÑA', 'WB-CANCELLED', status: 'Cancel Order'),
        ]));

        $response = $this->post(self::HOST . '/jnt/checker/upload', [
            'excel_file' => new UploadedFile($file, 'jnt.xlsx', null, null, true),
            'filter_date_start' => self::DATE,
        ])->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame($before, $table(), 'the check itself writes nothing');

        $page = $this->get('/jnt/checker?run=' . $query['run'])->assertOk()
            ->assertSee('ANA PIÑA')->assertSee('Ana Piña')->assertSee($broken)->assertSee('Tienda é');
        $expected = [1 => 'WB-ANA', 3 => 'WB-MARIA', 4 => 'WB-JOSE', 5 => 'WB-EVA', 6 => 'WB-CARL', 7 => 'WB-DAN', 10 => 'WB-BROKEN'];
        $updatable = array_column(app(JntCheckerRuns::class)->readResult($query['run'])['updatable'], 'waybill', 'id');
        ksort($updatable);
        $this->assertSame($expected, $updatable);
        $this->assertSame([2, 8, 9], $page->viewData('notInExcelRows')->pluck('id')->sort()->values()->all());

        $this->post('/jnt/checker/update', ['run' => $query['run']])->assertRedirect();
        $this->get('/jnt/checker?run=' . $query['run'])->assertSee('WAYBILL updated for 7 row(s).');

        foreach ($table() as $i => $order) {
            $this->assertSame($expected[$order['id']] ?? null, $order['waybill'], "order {$order['id']}");
            $this->assertSame(isset($expected[$order['id']]), $order['updated_at'] !== null, "order {$order['id']}");
            unset($order['waybill'], $order['updated_at'], $before[$i]['waybill'], $before[$i]['updated_at']);
            $this->assertSame($before[$i], $order, 'nothing else on the order changes');
        }
    }

    /** JNT344_ROUNDS sets how many times each matcher runs, taking turns. */
    public function test_S_344_7_2_a_large_upload_takes_about_the_same_time_and_memory(): void
    {
        $rounds = (int) (getenv('JNT344_ROUNDS') ?: 1);
        $rows = $orders = [];
        for ($i = 1; $i <= 12000; $i++) {
            $phone = '0917' . str_pad((string) ($i % 50 === 0 ? 1 : $i), 7, '0', STR_PAD_LEFT); // 1 in 50 is on one shared phone
            $name = $i % 10 === 0 ? "Niña Peña {$i}" : "Customer {$i}";
            $item = 'Item ' . ($i % 40) . ($i % 4 === 0 ? ' Jalapeño' : '');
            $rows[] = $this->row($i % 10 === 5 ? "NIÑA PEÑA {$i}" : $name, 'WB' . $i, $phone, $item);
            if ($i % 25 === 1) continue; // these rows have no order
            $orders[$i] = $this->order($i % 10 === 5 ? "Niña Peña {$i}" : $name, $phone, $item);
        }
        for ($i = 12001; $i <= 12500; $i++) { // these orders have no row
            $orders[$i] = $this->order("Customer {$i}", '0917' . str_pad((string) $i, 7, '0', STR_PAD_LEFT));
        }
        $this->seedTables($orders, [['Shop Sender', 'Shop']]);
        $file = $this->xlsx('big.xlsx', array_map('array_values', $rows));

        $matchers = ['base' => JntCheckerMatcherBefore344::class, 'new' => JntCheckerMatcher::class];
        foreach (['real .xlsx file' => $file, 'rows already read' => null] as $kind => $path) {
            if ($path === null) $this->useRows($rows);
            $time = $memory = $found = [];
            for ($round = 0; $round < $rounds; $round++) {
                foreach ($round % 2 ? array_reverse($matchers) : $matchers as $name => $matcher) {
                    gc_collect_cycles();
                    memory_reset_peak_usage();
                    $start = memory_get_usage();
                    $t = microtime(true);
                    $out = app($matcher)->run($path ?? $this->tmp . DIRECTORY_SEPARATOR . 'rows.xlsx', 'xlsx', 'big.xlsx',
                        self::DATE, null, 'likha.test', $this->tmp);
                    $time[$name][] = microtime(true) - $t;
                    $memory[$name][] = (memory_get_peak_usage() - $start) / 1048576;
                    $found[$name] = array_column($out['data']['updatable'], 'waybill', 'id');
                    unset($out);
                }
            }
            $this->assertSame([], array_diff_assoc($found['base'], $found['new']), "every match of today's rule is still there");
            $new = array_diff_assoc($found['new'], $found['base']);
            $this->assertCount(1200, $new); // 1 row in 10 differs only in Ñ, and each of those has an order
            foreach ($new as $id => $waybill) $this->assertSame("WB{$id}", $waybill);

            foreach (array_keys($matchers) as $name) {
                fwrite(STDOUT, sprintf("\n[344 timing] %s, %s, %d round(s): time average %.3f s, max %.3f s; extra memory average %.1f MB, max %.1f MB",
                    $kind, $name, $rounds, array_sum($time[$name]) / $rounds, max($time[$name]),
                    array_sum($memory[$name]) / $rounds, max($memory[$name])));
            }
            $this->assertLessThan(max($memory['base']) * 1.25, max($memory['new']));
            $this->assertLessThan(max($time['base']) * 3 + 1, max($time['new'])); // wide: it only catches a much slower matcher
        }
        fwrite(STDOUT, "\n");
    }

    // ================================================================
    // The random uploads and the test's own rule
    // ================================================================

    /** Each inner list looks like one person, item, page or sender, but some of its texts are really different. */
    private function families(): array
    {
        return [
            'name' => [
                ['Ana Piña', 'ANA PIÑA', 'ANA PIñA', 'ana  piña ', 'ANA PI' . self::BROKEN . 'A', 'Ana PiÃ±a'],
                ['Ana Pina', 'ANA PINA', 'Ana Pi?a', "Ana Pi\xF1a", "ANA PI\xD1A", "Ana Pin\u{303}a", 'ANA PIÑA 😀', 'Ana Piña 😀'],
                ['José Ñu', 'JOSÉ ÑU', 'José ñu', 'Jose Ñu', "Jos\xE9 Ñu"],
                ['Ben Uy', 'BEN UY', 'ben uy'],
                ['İan', 'ian', 'IAN'],
                [''],
            ],
            'item' => [
                ['Jalapeño', 'JALAPEÑO', 'jalapeño', 'JALAPE' . self::BROKEN . 'O', 'Jalapeno', "Jalape\xF1o", "JALAPE\xD1O"],
                ['Crème É', 'CRÈME É', 'CRÈME é', 'crème é', 'Creme E'],
                ['Soap', 'SOAP'],
            ],
            'page' => [
                ['Señora', 'SEÑORA', 'SE' . self::BROKEN . 'ORA', 'Senora', "Se\xF1ora"],
                ['Shop', 'SHOP'],
            ],
            'sender' => [
                ['Niña Éx', 'NIÑA ÉX', 'niña ÉX', 'NIñA éx', 'NI' . self::BROKEN . 'A Éx', 'Nina Ex', "Ni\xF1a Éx"],
                ['Shop Sender', 'SHOP SENDER'],
                ['Ñandú', 'ñandú', 'ÑANDÚ', 'ñandÚ'],
            ],
            'phone' => [
                ['09170000001', '639170000001', '9170000001'],
                ['09170000002', '+63 917 000 0002'],
                ['09999999999'],
                ['', 'none'],
                ['0'],
            ],
            'cod' => [['299', '₱299.00', '299.00'], ['499'], ['']],
        ];
    }

    /** @return array{0: array, 1: array, 2: array} rows, orders (by id) and sender mappings */
    private function randomUpload(Randomizer $r): array
    {
        // Each upload uses only some of the texts, so duplicates and shared phones come up often.
        $pools = [];
        foreach ($this->families() as $kind => $families) {
            $families = array_slice($r->shuffleArray($families), 0, $r->getInt(1, count($families)));
            $pools[$kind] = array_map(fn ($f) => array_slice($r->shuffleArray($f), 0, $r->getInt(1, count($f))), $families);
        }
        $family = fn (string $kind) => $r->getInt(0, count($pools[$kind]) - 1);
        $spelling = fn (string $kind, int $f) => $pools[$kind][$f][$r->getInt(0, count($pools[$kind][$f]) - 1)];
        $chance = fn (int $percent) => $r->getInt(1, 100) <= $percent;

        // The names in a sender list mostly lead to one page list. The table allows each exact name only once.
        $senders = $pageOf = [];
        foreach ($pools['sender'] as $s => $names) {
            $pageOf[$s] = $family('page');
            foreach ($names as $name) {
                if ($chance(35)) continue;
                $page = $chance(85) ? $spelling('page', $pageOf[$s]) : ($chance(20) ? '' : $spelling('page', $family('page')));
                $senders[] = [$name, $page];
            }
        }
        $senders = $r->shuffleArray($senders);

        $orders = $facts = [];
        for ($id = 1, $n = $r->getInt(1, 9); $id <= $n; $id++) {
            $facts[$id] = $id > 1 && $chance(30) ? $facts[$r->getInt(1, $id - 1)] : [ // sometimes the same order again
                'sender' => $family('sender'), 'name' => $family('name'), 'phone' => $family('phone'),
                'item' => $family('item'), 'cod' => $family('cod'),
            ];
            $f = $facts[$id];
            $orders[$id] = $this->order($spelling('name', $f['name']), $spelling('phone', $f['phone']),
                $spelling('item', $f['item']), $spelling('page', $pageOf[$f['sender']]), $spelling('cod', $f['cod']));
        }

        $rows = [];
        $waybill = 0;
        $row = function (array $f) use (&$waybill, $spelling, $chance) {
            return $this->row($spelling('name', $f['name']), $chance(95) ? 'WB' . ++$waybill : '', $spelling('phone', $f['phone']),
                $spelling('item', $f['item']), $spelling('sender', $f['sender']), $spelling('cod', $f['cod']),
                $chance(10) ? ' cancel  ORDER ' : 'Delivered');
        };
        foreach ($facts as $f) {
            for ($copies = $chance(75) ? ($chance(15) ? 2 : 1) : 0; $copies > 0; $copies--) $rows[] = $row($f);
        }
        for ($i = $r->getInt(0, 3); $i > 0; $i--) { // rows that don't come from an order
            $rows[] = $row(['name' => $family('name'), 'phone' => $family('phone'), 'item' => $family('item'),
                'sender' => $family('sender'), 'cod' => $family('cod')]);
        }
        for ($i = $rows && $chance(30) ? $r->getInt(1, 2) : 0; $i > 0; $i--) { // the same row again, sometimes with another name
            $again = $rows[$r->getInt(0, count($rows) - 1)];
            if ($chance(30)) $again['name'] = $spelling('name', $family('name'));
            $rows[] = $again;
        }
        // at least one row that isn't cancelled, because run() stops early without one
        $rows[] = $this->row('Nobody', 'WB0', '09188888888', 'Nothing');

        return [$r->shuffleArray($rows), $orders, $senders];
    }

    /**
     * The new matches spec 344 allows, worked out pair by pair from the made-up data and the base's result. It
     * compares texts with its own short list of letters, and phones and CODs by the list they come from.
     *
     * @return array{0: array<int, int>, 1: array<int, string[]>, 2: int} row => order id; row => why today's rule
     *   left it out; and how many rows fit a free order but stay unmatched because the choice isn't clear
     */
    private function allowedNewMatches(array $rows, array $orders, array $senders, array $before): array
    {
        $today = fn (string $text) => strtolower(trim(preg_replace('/\s+/', ' ', str_replace('Ã±', 'ñ', $text))));
        $new = function (string $text) use ($today) {
            $text = $today($text);

            return preg_match('//u', $text) === 1
                ? strtr($text, [self::BROKEN => 'ñ', 'Ñ' => 'ñ', 'É' => 'é', 'È' => 'è', 'Ú' => 'ú'])
                : $text;
        };
        $families = $this->families();
        $families['phone'][] = ['09188888888'];
        $listOf = function (string $kind, string $value) use ($families) {
            foreach ($families[$kind] as $i => $family) {
                if (in_array($value, $family, true)) return $i;
            }
            $this->fail("{$value} isn't in the {$kind} lists");
        };
        $noPhone = [$listOf('phone', ''), $listOf('phone', '0')];

        $live = [];
        foreach ($rows as $i => $row) {
            if ($today($row['status']) !== 'cancel order') $live[$i + 1] = $row;
        }

        // Each row's page: today's (from the last mapping row with that name), or the only page the joined names lead to.
        $page = $foundBy = [];
        foreach ($live as $n => $row) {
            $exact = '';
            $joined = [];
            foreach ($senders as [$name, $to]) {
                if ($today($name) === $today($row['sender'])) $exact = $to;
                if ($new($name) === $new($row['sender'])) $joined[$new($to)] = $to;
            }
            $foundBy[$n] = $exact !== '' ? 'today' : 'new';
            $page[$n] = $exact !== '' ? $exact : (count($joined) === 1 ? reset($joined) : '');
        }

        $rowFacts = $orderFacts = [];
        foreach ($live as $n => $row) {
            $rowFacts[$n] = ['page' => $page[$n], 'phone' => $listOf('phone', $row['phone']), 'item' => $row['item'],
                'cod' => $listOf('cod', $row['cod']), 'name' => $row['name']];
        }
        foreach ($orders as $id => $o) {
            $orderFacts[$id] = ['page' => $o['PAGE'], 'phone' => $listOf('phone', $o['PHONE NUMBER']), 'item' => $o['ITEM_NAME'],
                'cod' => $listOf('cod', $o['COD']), 'name' => $o['FULL NAME']];
        }

        $people = function (int $phone, \Closure $text) use ($rowFacts, $orderFacts) {
            $names = [];
            foreach (array_merge($rowFacts, $orderFacts) as $fact) {
                if ($fact['phone'] === $phone && $text($fact['name']) !== '') $names[] = $text($fact['name']);
            }

            return count(array_unique($names, SORT_STRING));
        };
        $needsName = fn (int $phone) => in_array($phone, $noPhone, true) || $people($phone, $new) > 1;
        $joins = fn (array $a, array $b) => $a['phone'] === $b['phone'] && $a['cod'] === $b['cod']
            && $new($a['page']) === $new($b['page']) && $new($a['item']) === $new($b['item'])
            && (!$needsName($a['phone']) || ($new($a['name']) !== '' && $new($a['name']) === $new($b['name'])));

        $used = array_filter($before, fn ($id) => $id !== null);
        $allowed = $reasons = [];
        $unclear = 0;
        foreach ($live as $n => $row) {
            if ($before[$n] !== null || $page[$n] === '') continue;
            $fits = array_keys(array_filter($orderFacts, fn ($o) => $joins($rowFacts[$n], $o)));
            $free = array_values(array_diff($fits, $used));
            if (!$free) continue;

            $rivals = array_values(array_filter(array_keys($live), fn ($m) => $page[$m] !== '' && $joins($rowFacts[$n], $rowFacts[$m])));
            $oneParcel = count($rivals) === 1
                || ($row['waybill'] !== '' && array_filter($rivals, fn ($m) => $live[$m]['waybill'] !== $row['waybill']) === []);
            if (count($fits) !== 1 || !$oneParcel || array_intersect($rivals, array_keys($used))) {
                $unclear++;
                continue;
            }
            if ($rivals[0] !== $n) continue; // the same parcel again: the first row already has the order

            $allowed[$n] = $free[0];
            $o = $orderFacts[$free[0]];
            $reasons[$n] = array_keys(array_filter([
                'sender' => $foundBy[$n] === 'new',
                'page' => $today($page[$n]) !== $today($o['page']),
                'item' => $today($row['item']) !== $today($o['item']),
                'name' => $today($row['name']) !== $today($o['name']) && $row['name'] !== '' && $o['name'] !== '',
            ]));
            if ($reasons[$n] === [] && $people($o['phone'], $today) > 1 && $people($o['phone'], $new) === 1) {
                $reasons[$n][] = 'phone no longer shared';
            }
        }

        return [$allowed, $reasons, $unclear];
    }

    /** Everything the screen gets is the same, apart from the allowed new matches and what follows from them. */
    private function assertSameExceptForNewMatches(array $before, array $after, array $allowed, string $label): void
    {
        $byRow = fn (array $data) => collect($data['results'])->keyBy('order_status')->sortKeys()->all();
        [$old, $new] = [$byRow($before), $byRow($after)];
        $this->assertSame(array_keys($old), array_keys($new), $label);

        $newPages = 0;
        foreach ($old as $status => $row) {
            $n = (int) substr($status, strrpos($status, '#') + 1);
            $canChange = isset($allowed[$n]) ? ['matched' => 1, 'matched_id' => 1, 'macro_full_name' => 1] : [];
            if ($row['page'] === self::NOT_FOUND && $new[$status]['page'] !== self::NOT_FOUND) {
                $newPages++;
                $canChange['page'] = 1; // only the new rule finds the sender
            }
            $this->assertSame(array_keys($row), array_keys($new[$status]), "{$label}, row {$n}");
            $this->assertSame(array_diff_key($row, $canChange), array_diff_key($new[$status], $canChange), "{$label}, row {$n}");
        }

        $added = count($allowed);
        $this->assertSame(
            [$before['matchedCount'] + $added, $before['notMatchedCount'] - $added, $before['notInExcelCount'] - $added,
                $before['mappingMissingCount'] - $newPages, $before['skippedCancelCount']],
            [$after['matchedCount'], $after['notMatchedCount'], $after['notInExcelCount'],
                $after['mappingMissingCount'], $after['skippedCancelCount']],
            $label
        );
        $this->assertSame(
            array_values(array_filter($before['notInExcelRows'], fn ($o) => !in_array($o['id'], $allowed, true))),
            $after['notInExcelRows'],
            $label
        );
        $updatable = fn (array $data) => array_column($data['updatable'], 'waybill', 'id');
        $this->assertSame([], array_diff_assoc($updatable($before), $updatable($after)), $label);
        $this->assertSame([], array_diff(array_keys(array_diff_key($updatable($after), $updatable($before))), $allowed), $label);
    }

    // ================================================================
    // helpers
    // ================================================================

    private function row(string $name, ?string $waybill = null, string $phone = self::PHONE, string $item = 'Soap',
        string $sender = 'Shop Sender', string $cod = '299', string $status = 'Delivered'): array
    {
        return ['waybill' => $waybill ?? 'WB-' . ++self::$waybills, 'sender' => $sender, 'name' => $name, 'phone' => $phone,
            'item' => $item, 'cod' => $cod, 'status' => $status, 'fee' => '120'];
    }

    private function order(string $name, string $phone = self::PHONE, string $item = 'Soap', string $page = 'Shop', string $cod = '299'): array
    {
        return ['PAGE' => $page, 'FULL NAME' => $name, 'PHONE NUMBER' => $phone, 'ITEM_NAME' => $item, 'COD' => $cod,
            'TIMESTAMP' => '10:00:00 05-11-2026', 'STATUS' => 'PROCEED'];
    }

    /**
     * One whole check. A plain list of orders gets the ids 1, 2, 3... Each row that isn't cancelled gets its number
     * in its status ("Delivered #2"), because the results are sorted and two rows can be the same.
     *
     * @return array<int, int|null> row number (from 1; cancelled rows are left out) => the order's id, or null
     */
    private function check(array $rows, array $orders, array $senders = [['Shop Sender', 'Shop']], string $matcher = JntCheckerMatcher::class): array
    {
        $this->seedTables(array_is_list($orders) ? array_combine(range(1, count($orders)), $orders) : $orders, $senders);
        foreach ($rows as $i => $row) {
            if (!str_contains(strtolower($row['status']), 'cancel')) $rows[$i]['status'] .= ' #' . ($i + 1);
        }
        $this->useRows($rows);

        $out = app($matcher)->run($this->tmp . DIRECTORY_SEPARATOR . 'rows.xlsx', 'xlsx', 'rows.xlsx', self::DATE, null, 'likha.test', $this->tmp);
        $this->assertNull($out['error']);
        $this->data = $out['data'];

        $matches = [];
        foreach ($this->data['results'] as $result) {
            $this->assertSame($result['matched'], $result['matched_id'] !== null);
            $matches[(int) substr($result['order_status'], strrpos($result['order_status'], '#') + 1)] = $result['matched_id'];
        }
        ksort($matches);

        return $matches;
    }

    private function seedTables(array $orders, array $senders): void
    {
        DB::table('macro_output')->delete();
        DB::table('page_sender_mappings')->delete();
        $rows = [];
        foreach ($orders as $id => $order) $rows[] = ['id' => $id] + $order;
        foreach (array_chunk($rows, 500) as $chunk) DB::table('macro_output')->insert($chunk);
        foreach ($senders as [$name, $page]) {
            DB::table('page_sender_mappings')->insert(['SENDER_NAME' => $name, 'PAGE' => $page]);
        }
    }

    private function useRows(array $rows): void
    {
        IOFactory::registerReader('Xlsx', RowsReader::class);
        RowsReader::$rows = array_map(
            fn ($row) => array_combine(range('A', 'H'), array_values($row)),
            array_merge([self::HEADER], $rows)
        );
    }

    private function xlsx(string $name, array $rows): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach (array_merge([self::HEADER], $rows) as $r => $row) {
            foreach ($row as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_STRING); // keeps a phone's first 0
            }
        }
        $path = $this->tmp . DIRECTORY_SEPARATOR . $name;
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($dir);
    }
}

/** Stands in for the .xlsx reader: gives the matcher exactly these rows, with any bytes. */
class RowsReader extends BaseReader
{
    /** The header and the rows, each by column letter, as Worksheet::toArray() gives them. */
    public static array $rows = [];

    public function canRead(string $filename): bool
    {
        return true;
    }

    public function load(string $filename, int $flags = 0): Spreadsheet
    {
        return new RowsBook();
    }
}

class RowsBook extends Spreadsheet
{
    public function getActiveSheet()
    {
        return new RowsSheet();
    }
}

class RowsSheet extends Worksheet
{
    public function toArray($nullValue = null, bool $calculateFormulas = true, bool $formatData = true, bool $returnCellRef = false, ...$more): array
    {
        return RowsReader::$rows;
    }
}
