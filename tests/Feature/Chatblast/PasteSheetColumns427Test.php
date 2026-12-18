<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PageSettingsScreen;
use App\Services\ChatbotFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 427 (amendment 427-1: the old grid's paste, restored): Page settings > Paste values > Paste a row, the browser
 * side in node (public/js/chatbot-paste.js through tests/js/call.cjs). The columns are the editor's row_columns as
 * PageSettingsScreen::rowColumns builds them (the page columns, then the old grid's order: Seq Img 1, Seq 1, …).
 * The server side (the AI and the Seq order rule) is PageSettingsPasteMap427Test. Without node: skipped.
 */
class PasteSheetColumns427Test extends TestCase
{
    private const SCRIPT = 'public/js/chatbot-paste.js';
    private const RUNNER = 'tests/js/call.cjs';
    private const PAGE = 'Daily Cart Shop';

    private static ?bool $node = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$node === null) {
            try {
                $probe = new Process(['node', '--version']);
                $probe->run();
                self::$node = $probe->isSuccessful();
            } catch (\Throwable $e) {
                self::$node = false;
            }
        }
        if (!self::$node) $this->markTestSkipped('skipped: node not found');
    }

    private function call(string $fn, mixed ...$args): mixed
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root . '/' . self::RUNNER, $root . '/' . self::SCRIPT, 'ChatbotPaste']);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn . ': ' . ($out['error'] ?? ''));

        return $out['value'];
    }

    /** The editor's row_columns (PageSettingsScreen::rowColumns without a database: the default botfields). */
    public static function columns(): array
    {
        $out = [['key' => '_page', 'label' => 'Page name', 'kind' => 'meta'], ['key' => '_page_id', 'label' => 'Page ID', 'kind' => 'meta'],
            ['key' => '_active', 'label' => 'Bot', 'kind' => 'meta'], ['key' => 'flow', 'label' => 'Flow', 'kind' => 'meta']];
        foreach (ChatbotFields::defaults() as $key => $label) {
            if ($key !== 'flow') $out[] = ['key' => $key, 'label' => PageSettingsScreen::label($key, $label), 'kind' => PageSettingsScreen::kind($key)];
        }
        $out[] = ['key' => 'shop_details', 'label' => 'Shop details', 'kind' => 'auto'];

        return $out;
    }

    /** The editor's fields (st.data.fields): every botfield, SHOP DETAILS read-only. */
    private static function fields(): array
    {
        return array_values(array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'kind' => $c['kind'], 'editable' => $c['key'] !== 'shop_details', 'secret' => false],
            array_filter(self::columns(), fn ($c) => $c['kind'] !== 'meta')));
    }

    /** What the page has now: old texts and images in Seq 1–10. */
    private static function current(): array
    {
        $cur = ['price' => '249'];
        for ($i = 1; $i <= 10; $i++) {
            $cur['seq_' . $i] = 'Old text ' . $i;
            $cur['seq_img_' . $i] = 'https://botcake.pro/i/old' . $i . '.jpg';
        }

        return $cur;
    }

    /** One line as Google Sheets puts it on the clipboard: a cell with a line break, tab or quote is quoted. */
    public static function line(array $cells): string
    {
        return implode("\t", array_map(fn ($v) => preg_match('/[\t\n\r"]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v, $cells));
    }

    public static function text(int $i): string
    {
        return "Hi po! Follow-up {$i}\nline 2 with \"quote\" ✅";
    }

    public static function img(int $i): string
    {
        return "https://botcake.pro/i/new{$i}.jpg";
    }

    /** The staff sheet's names and one data row: page name, page ID, PRICE, all texts, all images, a column of their own. */
    public static function staffCells(string $text = 'Seq %da', string $img = 'Seq Img %da'): array
    {
        $names = ['PAGE NAME', 'PAGE ID', 'PRICE'];
        $values = [self::PAGE, '123456789', '299'];
        for ($i = 1; $i <= 10; $i++) { $names[] = sprintf($text, $i); $values[] = self::text($i); }
        for ($i = 1; $i <= 10; $i++) { $names[] = sprintf($img, $i); $values[] = self::img($i); }
        $names[] = 'Notes';
        $values[] = 'ok na';

        return [$names, $values];
    }

    /** The staff sheet as pasted: the header line and the row (CRLF between, as Sheets copies two rows). */
    public static function staffSheet(string $text = 'Seq %da', string $img = 'Seq Img %da'): string
    {
        [$names, $values] = self::staffCells($text, $img);

        return self::line($names) . "\r\n" . self::line($values);
    }

    /** The preview the staff sheet must give, field by field in the editor's order: Price, Seq Img 1, Seq 1, … Seq 10. */
    public static function staffPreview(): array
    {
        $rows = ['price|299'];
        for ($i = 1; $i <= 10; $i++) { $rows[] = 'seq_img_' . $i . '|' . self::img($i); $rows[] = 'seq_' . $i . '|' . self::text($i); }

        return $rows;
    }

    private function plan(string $text, bool $sheet = true, ?string $start = null): array
    {
        $start ??= $this->call('autoStart', $text, [['page' => self::PAGE, 'page_id' => '123456789']], self::columns());

        return $this->call('plan', ['text' => $text, 'columns' => self::columns(), 'targets' => [['page' => self::PAGE, 'cells' => self::current()]],
            'startKey' => $start, 'blanksEmpty' => false, 'firstRowOnly' => true] + ($sheet ? ['sheet' => true] : []));
    }

    /** "key|value" of the fields the plan changes, without the page columns, in the editor's field order. */
    private static function changed(array $plan): array
    {
        return self::inFieldOrder(array_map(fn ($c) => $c['key'] . '|' . $c['value'], array_filter($plan['changes'], fn ($c) => $c['status'] === 'changed' && $c['key'][0] !== '_')));
    }

    /** "key|…" lines sorted by the editor's field order (the preview lists them in the paste's column order). */
    private static function inFieldOrder(array $lines): array
    {
        $at = array_flip(array_column(self::columns(), 'key'));
        $lines = array_values($lines);
        usort($lines, fn ($a, $b) => $at[strtok($a, '|')] <=> $at[strtok($b, '|')]);

        return $lines;
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'Seq 1a' => ['Seq 1a', 'seq_1'], 'Seq 10a' => ['Seq 10a', 'seq_10'], 'seq 3b' => ['seq 3b', 'seq_3'],
            'Seq Img 1a' => ['Seq Img 1a', 'seq_img_1'], 'SEQ IMG 10A' => ['SEQ IMG 10A', 'seq_img_10'], 'Seq Image 2' => ['Seq Image 2', 'seq_img_2'],
            'Seq 1' => ['Seq 1', 'seq_1'], 'Seq Img 1' => ['Seq Img 1', 'seq_img_1'],
            'Follow-up text 1' => ['Follow-up text 1', 'seq_1'], 'Follow-up img 1' => ['Follow-up img 1', 'seq_img_1'],
            'Follow-up 1 text' => ['Follow-up 1 text', 'seq_1'], 'Follow-up 1 image' => ['Follow-up 1 image', 'seq_img_1'],
            'followup  4  IMAGE' => ['followup  4  IMAGE', 'seq_img_4'], 'PAGE NAME' => ['PAGE NAME', '_page'], 'Page ID' => ['Page ID', '_page_id'],
            'ITEM NAME IN JNT DASHBOARD' => ['ITEM NAME IN JNT DASHBOARD', 'item_name_in_jnt_dashboard'],
        ];
    }

    #[DataProvider('names')]
    public function test_S_427_1_a_header_name_of_the_staff_sheet_maps_its_column_by_name(string $name, string $key): void
    {
        $text = self::line(['PRICE', $name]) . "\n" . self::line(['299', 'A value']);
        $this->assertSame(['price', $key], $this->call('positionKeys', $text, self::columns(), 'seq_img_1', true), 'the guesses for the AI');
        $this->assertSame(['cells' => ['299', 'A value'], 'header' => ['PRICE', $name]], $this->call('aiRow', $text, self::columns(), true));
        $plan = $this->plan($text);
        $this->assertTrue($plan['byName']);
        $this->assertSame([], $plan['ignored']);
    }

    public function test_S_427_1_names_map_whatever_the_order_and_a_column_of_their_own_is_ignored(): void
    {
        $plan = $this->plan(self::line(['Seq Img 2a', 'Seq Img 1a', 'Remarks', 'Seq 2a', 'Seq 1a', 'PRICE']) . "\n"
            . self::line([self::img(2), self::img(1), 'x', self::text(2), self::text(1), '299']));

        $this->assertNull($plan['error']);
        $this->assertSame(['Remarks'], $plan['ignored']);
        $this->assertSame(['price|299', 'seq_img_1|' . self::img(1), 'seq_1|' . self::text(1), 'seq_img_2|' . self::img(2), 'seq_2|' . self::text(2)], self::changed($plan));
    }

    public function test_S_427_2_the_staff_sheet_gives_the_ai_its_row_and_name_guesses_and_the_preview_puts_every_value_in_its_field(): void
    {
        foreach (['Seq %da / Seq Img %da' => ['Seq %da', 'Seq Img %da'], 'Follow-up text %d / Follow-up img %d' => ['Follow-up text %d', 'Follow-up img %d']] as $case => [$t, $i]) {
            [$names, $values] = self::staffCells($t, $i);
            $text = self::staffSheet($t, $i);
            // The AI gets the data row (never the header line as values) and the header as its hint.
            $this->assertSame(['cells' => $values, 'header' => $names], $this->call('aiRow', $text, self::columns(), true), $case);
            // Its guesses are the header's fields: the AI keeps them unless a cell clearly belongs elsewhere.
            $guesses = $this->call('positionKeys', $text, self::columns(), '_page', true);
            $want = ['_page', '_page_id', 'price'];
            for ($n = 1; $n <= 10; $n++) $want[] = 'seq_' . $n;
            for ($n = 1; $n <= 10; $n++) $want[] = 'seq_img_' . $n;
            $want[] = null;
            $this->assertSame($want, $guesses, $case);

            // The AI's answer (here: it kept the guesses) as the preview: each value exactly as pasted, in its field.
            $mapping = array_map(fn ($k, $n) => ['cell' => $n, 'key' => $k && $k[0] !== '_' ? $k : null, 'confidence' => 'high'], $guesses, array_keys($guesses));
            $p = $this->call('aiChanges', ['cells' => $values, 'mapping' => $mapping, 'fields' => self::fields(), 'current' => self::current(), 'blanksEmpty' => false]);
            $this->assertSame(self::staffPreview(), self::inFieldOrder(array_map(fn ($c) => $c['key'] . '|' . $c['value'], $p['changes'])), $case);
            $this->assertSame([], $p['conflicts'], $case);

            // Without the AI (off or failed): the header/position mapping, by the same names.
            $plan = $this->plan($text);
            $this->assertTrue($plan['byName'], $case);
            $this->assertSame(['Notes'], $plan['ignored'], $case);
            $this->assertSame(self::staffPreview(), self::changed($plan), $case . ': fallback');
        }
    }

    public function test_S_427_3_a_row_without_header_is_guessed_in_the_old_sheet_order_and_the_ais_notes_and_low_values_show(): void
    {
        [, $values] = self::staffCells();
        // No header: the guesses are the old grid's order from "Starting at field" (Auto: the page's name = column A).
        $guesses = $this->call('positionKeys', self::line($values), self::columns(), '_page', true);
        $this->assertSame(['_page', '_page_id', '_active', 'flow', 'price', 'quantity'], array_slice($guesses, 0, 6));
        $this->assertSame(['cells' => $values, 'header' => null], $this->call('aiRow', self::line($values), self::columns(), true));

        // The server's answer after the Seq order rule (PageSettingsPasteMap427Test): notes and "low" are shown.
        $mapping = [['cell' => 2, 'key' => 'price', 'confidence' => 'high'], ['cell' => 3, 'key' => 'seq_1', 'confidence' => 'high'],
            ['cell' => 4, 'key' => 'seq_2', 'confidence' => 'medium', 'note' => 'in order after Seq 1'], ['cell' => 13, 'key' => 'seq_img_1', 'confidence' => 'low'],
            ['cell' => 14, 'key' => 'seq_1', 'confidence' => 'low']];
        $p = $this->call('aiChanges', ['cells' => $values, 'mapping' => $mapping, 'fields' => self::fields(), 'current' => self::current(), 'blanksEmpty' => false]);
        $this->assertSame(['price|299|', 'seq_1|' . self::text(1) . '|', 'seq_2|' . self::text(2) . '|in order after Seq 1', 'seq_img_1|' . self::img(1) . '|Not sure: check this'],
            array_map(fn ($c) => $c['key'] . '|' . $c['value'] . '|' . $c['note'], $p['changes']));
        $this->assertSame(['Follow-up 1 text'], $p['conflicts'], 'a second value for Seq 1 is named, not put in');
    }

    /**
     * The second live case (page "Frame Perfection", 2026-12-18): a row of 10 follow-up texts then 10 image links put
     * the texts in Follow-up 1–10 text and the images in Follow-up 11+ (image and text). Every layout of that row must
     * give the images to Follow-up 1–10 image and the texts to Follow-up 1–10 text, and nothing to 11–20.
     */
    public function test_S_427_3_ten_texts_then_ten_images_go_to_follow_up_1_to_10_never_11_to_20(): void
    {
        $texts = array_map(fn ($n) => self::text($n), range(1, 10));
        $imgs = array_map(fn ($n) => self::img($n), range(1, 10));
        $gapped = [];
        foreach ($texts as $t) array_push($gapped, '', $t); // the old grid's layout with its image columns left empty
        $want = [];
        for ($n = 1; $n <= 10; $n++) { $want[] = 'seq_img_' . $n . '|' . self::img($n); $want[] = 'seq_' . $n . '|' . self::text($n); }
        $guess = array_merge(array_map(fn ($n) => 'seq_' . $n, range(1, 10)), array_map(fn ($n) => 'seq_img_' . $n, range(1, 10)));

        foreach (['texts then images, from Follow-up 1 image' => [self::line([...$texts, ...$imgs]), 'seq_img_1', $guess],
            'texts in the old layout (empty image columns), then images' => [self::line([...$gapped, ...$imgs]), 'seq_img_1', array_merge(array_merge(...array_map(fn ($n) => [null, 'seq_' . $n], range(1, 10))), array_slice($guess, 10))],
            'texts then images, from Follow-up 1 text' => [self::line([...$texts, ...$imgs]), 'seq_1', $guess],
            'header "Follow-up 1 text" … "Follow-up 10 image"' => [self::line([...array_map(fn ($n) => "Follow-up $n text", range(1, 10)), ...array_map(fn ($n) => "Follow-up $n image", range(1, 10))]) . "\n" . self::line([...$texts, ...$imgs]), 'price', $guess],
        ] as $case => [$text, $start, $guesses]) {
            // The guesses the AI gets, and the header/position mapping without the AI.
            $this->assertSame($guesses, $this->call('positionKeys', $text, self::columns(), $start, true), $case . ': guesses');
            $plan = $this->plan($text, true, $start);
            $this->assertNull($plan['error'], $case);
            $this->assertSame($want, self::changed($plan), $case . ': fallback');
            // The AI keeping the guesses: the same preview.
            $row = $this->call('aiRow', $text, self::columns(), true);
            $mapping = array_map(fn ($k, $i) => ['cell' => $i, 'key' => $k, 'confidence' => 'high'], $guesses, array_keys($guesses));
            $p = $this->call('aiChanges', ['cells' => $row['cells'], 'mapping' => $mapping, 'fields' => self::fields(), 'current' => [], 'blanksEmpty' => false]);
            $this->assertSame($want, self::inFieldOrder(array_map(fn ($c) => $c['key'] . '|' . $c['value'], $p['changes'])), $case . ': AI');
        }

        // The old grid's own order (image, text, image, text …) still goes by position.
        $old = [];
        for ($n = 1; $n <= 10; $n++) array_push($old, self::img($n), self::text($n));
        $this->assertSame($want, self::changed($this->plan(self::line($old), true, 'seq_img_1')));
    }

    /** Review 427 (major): only an IMAGE link in a text slot reorders; a follow-up text that is a plain link stays a text. */
    public function test_S_427_3_a_follow_up_text_that_is_a_shop_link_never_reorders_the_row(): void
    {
        $old = [];
        for ($n = 1; $n <= 10; $n++) array_push($old, self::img($n), $n === 2 ? 'https://shopee.ph/x' : self::text($n));
        $want = [];
        for ($n = 1; $n <= 10; $n++) { $want[] = 'seq_img_' . $n . '|' . self::img($n); $want[] = 'seq_' . $n . '|' . ($n === 2 ? 'https://shopee.ph/x' : self::text($n)); }
        $positions = [];
        for ($n = 1; $n <= 10; $n++) array_push($positions, 'seq_img_' . $n, 'seq_' . $n);

        $this->assertSame($positions, $this->call('positionKeys', self::line($old), self::columns(), 'seq_img_1', true), 'by position');
        $this->assertSame($want, self::changed($this->plan(self::line($old), true, 'seq_img_1')));

        // Texts first with a shop link among them, then images: the images still go to Seq Img 1…10, the link stays Seq 2.
        $texts = array_map(fn ($n) => $n === 2 ? 'https://shopee.ph/x' : self::text($n), range(1, 10));
        $imgs = array_map(fn ($n) => $n === 3 ? 'https://cdn.example.test/p3.JPG?w=600' : self::img($n), range(1, 10));
        $keys = $this->call('positionKeys', self::line([...$texts, ...$imgs]), self::columns(), 'seq_img_1', true);
        $this->assertSame(array_merge(array_map(fn ($n) => 'seq_' . $n, range(1, 10)), array_map(fn ($n) => 'seq_img_' . $n, range(1, 10))), $keys);
    }

    /** Review 427 (minor): a second column for the same field ("Seq 1a", "Seq 1b") is listed as ignored, never silently dropped. */
    public function test_S_427_1_a_second_column_for_the_same_field_is_listed_as_ignored(): void
    {
        $text = self::line(['Seq 1a', 'Seq 1b', 'PRICE']) . "\n" . self::line(['first', 'second', '299']);
        $plan = $this->plan($text);
        $this->assertSame(['Seq 1b'], $plan['ignored']);
        $this->assertSame(['price|299', 'seq_1|first'], self::changed($plan));
        $this->assertSame(['seq_1', null, 'price'], $this->call('positionKeys', $text, self::columns(), 'price', true), 'the AI gets no second guess for Seq 1');
    }

    /** Review 427 (minors): the page type's fields only, a new answer ticks every field again, the limit's own words. */
    public function test_S_427_the_editor_pastes_only_shown_fields_and_shows_the_limit(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-editor.js');
        $this->assertStringContainsString('fields: st.data.fields.filter(shown)', $src);
        $this->assertMatchesRegularExpression("/if \\(seq !== ai\\.seq\\) return;\\s*off = \\{\\};/", $src, 'the answer replaces the preview: no field stays unticked');
        $this->assertStringContainsString("r.status === 429 && r.data.error", $src);
    }

    public function test_S_427_8_without_the_sheet_option_the_old_callers_read_as_before(): void
    {
        // The old grid's Edit, the list's bulk paste and Table view do not pass sheet: the staff header is not read there.
        $this->assertFalse($this->plan(self::staffSheet(), false, 'price')['byName']);
        [$names] = self::staffCells();
        $this->assertSame(['cells' => $names, 'header' => null], $this->call('aiRow', self::staffSheet(), self::columns()));
        $this->assertSame('price', $this->call('positionKeys', "PRICE\tSeq 1a\n1\t2", self::columns(), 'price')[0]);
    }

    public function test_S_427_the_editor_pastes_a_row_through_the_old_grids_ai_mapping(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-editor.js');
        $this->assertStringContainsString("api('paste-map', 'POST', {page: pg.page, cells: row.cells, header: row.header, guesses: guesses})", $src);
        $this->assertStringContainsString('P.aiRow(rowText, cols, true)', $src);
        $this->assertStringContainsString('P.positionKeys(rowText, cols, startFor(), true)', $src);
        $this->assertStringContainsString('P.aiChanges({cells: ai.row.cells, mapping: ai.mapping', $src);
        $this->assertStringContainsString('firstRowOnly: true, sheet: true', $src, 'the fallback: header/position mapping');
        $this->assertStringContainsString('if (seq !== ai.seq) return;', $src, 'only the last paste counts');
    }
}
