<?php

namespace Tests\Feature\Chatblast;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Spec 355, S-355.3: Get row on each kind of source: found fills the chosen fields, not_found leaves them, an empty value
 * reads nothing, the many-matches and match options, values kept as text, and a renamed column or tab fails.
 */
class TableStepsGetRowTest extends TableStepsTestCase
{
    private function sheetRows(): void
    {
        $this->tabs['Orders'] = [
            ['Waybill', 'Status', 'Phone', 'Amount', 'Date'],
            ['WB-100', 'Pending', '09171234567', '1,200.50', '2026-12-05'],
            ['WB-200', 'Shipped', '09181112222', '99', '12/05/2026'],
            ['WB-100', 'Delivered', '09190000000', '1,500.00', '2026-12-06'],
            ['', 'Blank waybill', '', '', ''],
        ];
    }

    private function apiFake(array $data, int $status = 200): void
    {
        Http::fake(['api.example.com/*' => Http::response(['data' => $data], $status)]);
    }

    private function getRow(string $source, string $column, string $value, array $save, array $over = [], string $input = 'hi', bool $test = false)
    {
        return $this->step('get_row', ['source' => $source, 'column' => $column, 'value' => $value, 'save' => array_map(fn ($c, $f) => ['column' => $c, 'field' => $f], array_keys($save), $save)] + $over, $input, $test);
    }

    public function test_S_355_3_1_each_kind_of_source_takes_found_and_fills_the_chosen_fields(): void
    {
        // Sheet
        $this->sheetRows();
        $run = $this->getRow($this->sheetSource(), 'Waybill', '{{last_input}}', ['Status' => 'saved status', 'Amount' => 'order amount'], [], 'WB-200');
        $this->assertSame(['found', 'Found row 3 (1 match); saved SAVED STATUS, ORDER AMOUNT'], self::out($run));
        $this->assertSame(['Shipped', '99'], [$this->field('saved status'), $this->field('order amount')]);

        // Our table (the seed: macro_output, read only)
        $this->orders([['waybill' => 'JT0001', 'STATUS' => 'PROCEED', 'FULL NAME' => 'Ana Cruz', 'ITEM' => 'Soap x2']]);
        $run = $this->getRow($this->tableSource(), 'waybill', 'JT0001', ['STATUS' => 'mo status', 'FULL NAME' => 'mo name', 'ITEM' => 'mo item']);
        $this->assertSame('found', self::out($run)[0]);
        $this->assertSame(['PROCEED', 'Ana Cruz', 'Soap x2'], [$this->field('mo status'), $this->field('mo name'), $this->field('mo item')]);

        // API
        $this->apiFake([['waybill' => 'JT9', 'shipment' => ['status' => 'In transit'], 'customer' => ['name' => 'Ben']]]);
        $run = $this->getRow($this->apiSource(), 'waybill', 'JT9', ['status' => 'api status', 'name' => 'api name']);
        $this->assertSame(['found', 'Found item 1 (1 match); saved API STATUS, API NAME'], self::out($run));
        $this->assertSame(['In transit', 'Ben'], [$this->field('api status'), $this->field('api name')]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.example.com/orders?waybill=JT9' && $r->method() === 'GET' && $r->header('Authorization') === ['Bearer ' . self::KEY]);
        $this->assertContains('table', array_column($run->events, 'type'));
    }

    public function test_S_355_3_2_no_match_takes_not_found_and_leaves_the_fields_and_an_empty_value_reads_nothing(): void
    {
        $this->sheetRows();
        $sheet = $this->sheetSource();
        $table = $this->tableSource();
        $this->apiFake([]);
        $api = $this->apiSource();
        (new \App\Services\Chatbot\CustomerFields(1001, self::PSID))->set('saved status', 'OLD');

        foreach ([[$sheet, 'Waybill'], [$table, 'waybill'], [$api, 'waybill']] as [$src, $col]) {
            $run = $this->getRow($src, $col, 'NOPE-1', [$col === 'Waybill' ? 'Status' : ($src === $api ? 'status' : 'STATUS') => 'saved status']);
            $this->assertSame('not_found', self::out($run)[0], $src);
            $this->assertStringContainsString('0 matches', self::out($run)[1]);
            $this->assertSame('OLD', $this->field('saved status'));
        }
        $this->assertSame(1, $this->google['rows']);
        Http::assertSentCount(1);

        // An empty value: not_found, no Google call, no HTTP call, no query; never matches the blank cell.
        DB::enableQueryLog();
        foreach ([[$sheet, 'Waybill'], [$table, 'waybill'], [$api, 'waybill']] as [$src, $col]) {
            $run = $this->getRow($src, $col, '{{nothing here}}', [$col === 'Waybill' ? 'Status' : ($src === $api ? 'status' : 'STATUS') => 'saved status'], [], '   ');
            $this->assertSame(['not_found', 'Nothing to look for (the value is empty): not_found, nothing read'], self::out($run));
        }
        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'macro_output')));
        $this->assertSame(1, $this->google['rows']);
        Http::assertSentCount(1);
        $this->assertSame('OLD', $this->field('saved status'));
    }

    public function test_S_355_3_3_many_matches_take_the_newest_by_default_the_oldest_or_fail_and_the_note_counts_them(): void
    {
        $this->sheetRows();
        $sheet = $this->sheetSource();
        $this->orders([['waybill' => 'JT7', 'STATUS' => 'first'], ['waybill' => 'JT7', 'STATUS' => 'second'], ['waybill' => 'JT7', 'STATUS' => 'third']]);
        $table = $this->tableSource();
        $this->apiFake([['waybill' => 'JT7', 'shipment' => ['status' => 'a1']], ['waybill' => 'JT7', 'shipment' => ['status' => 'a2']]]);
        $api = $this->apiSource();

        $cases = [
            [$sheet, 'Waybill', 'WB-100', 'Status', ['Delivered', 'Pending'], '2 matches'],
            [$table, 'waybill', 'JT7', 'STATUS', ['third', 'first'], '3 matches'],
            [$api, 'waybill', 'JT7', 'status', ['a2', 'a1'], '2 matches'],
        ];
        foreach ($cases as [$src, $col, $value, $save, [$newest, $oldest], $count]) {
            $run = $this->getRow($src, $col, $value, [$save => 'pick']);
            $this->assertSame('found', self::out($run)[0]);
            $this->assertStringContainsString($count, self::out($run)[1]);
            $this->assertSame($newest, $this->field('pick'), 'newest is the default');
            $this->getRow($src, $col, $value, [$save => 'pick'], ['pick' => 'oldest']);
            $this->assertSame($oldest, $this->field('pick'));
            $run = $this->getRow($src, $col, $value, [$save => 'pick'], ['pick' => 'error']);
            $this->assertSame('failed', self::out($run)[0]);
            $this->assertStringContainsString($count . ': the step takes only one', self::out($run)[1]);
            $this->assertSame($oldest, $this->field('pick'), 'failed saves nothing');
        }
    }

    public function test_S_355_3_4_exact_matching_or_ignoring_case_and_extra_spaces(): void
    {
        $this->tabs['Orders'] = [['Code', 'Name'], ['AB  123', 'Spaced'], ['ab-9', 'Lower']];
        $sheet = $this->sheetSource();
        $this->allowLeads();
        DB::table('leads')->insert([['code' => 'Lead  One', 'name' => 'L1'], ['code' => 'Lead_One', 'name' => 'Underscore']]);
        $table = $this->tableSource('leads', 'Leads');

        $this->assertSame('not_found', self::out($this->getRow($sheet, 'Code', 'ab 123', ['Name' => 'n']))[0]);
        $this->assertSame('found', self::out($this->getRow($sheet, 'Code', '  ab 123 ', ['Name' => 'n'], ['match' => 'loose']))[0]);
        $this->assertSame('Spaced', $this->field('n'));
        $this->assertSame('not_found', self::out($this->getRow($sheet, 'Code', 'AB-9', ['Name' => 'n']))[0]);

        $this->assertSame('not_found', self::out($this->getRow($table, 'code', 'lead one', ['name' => 'n']))[0]);
        $run = $this->getRow($table, 'code', 'LEAD ONE', ['name' => 'n'], ['match' => 'loose']);
        $this->assertSame(['found', 'Found row 1 (1 match); saved N'], self::out($run), 'the _ of "Lead_One" is not a wildcard');
        $this->assertSame('L1', $this->field('n'));
    }

    public function test_S_355_3_5_values_are_compared_and_kept_as_text(): void
    {
        $this->sheetRows();
        $sheet = $this->sheetSource();
        $run = $this->getRow($sheet, 'Phone', '09171234567', ['Amount' => 'amount', 'Date' => 'day', 'Phone' => 'phone']);
        $this->assertSame('found', self::out($run)[0]);
        $this->assertSame(['1,200.50', '2026-12-05', '09171234567'], [$this->field('amount'), $this->field('day'), $this->field('phone')]);
        $this->assertSame('not_found', self::out($this->getRow($sheet, 'Phone', '9171234567', ['Amount' => 'x']))[0], 'no number conversion');

        $this->allowLeads();
        DB::table('leads')->insert(['code' => '007', 'name' => '1,200.50', 'note' => '12/05/2026']);
        $this->getRow($this->tableSource('leads', 'Leads'), 'code', '007', ['name' => 'amount', 'note' => 'day']);
        $this->assertSame(['1,200.50', '12/05/2026'], [$this->field('amount'), $this->field('day')]);
        $this->assertSame('not_found', self::out($this->getRow($this->tableSource('leads', 'Leads 2'), 'code', '7', ['name' => 'x']))[0]);

        $this->apiFake([['waybill' => '0042', 'shipment' => ['status' => 1200.5], 'customer' => ['name' => true]]]);
        $this->getRow($this->apiSource(), 'waybill', '0042', ['status' => 'api status', 'name' => 'api name']);
        $this->assertSame(['1200.5', 'true'], [$this->field('api status'), $this->field('api name')]);
    }

    public function test_S_355_3_6_a_renamed_column_or_tab_takes_failed(): void
    {
        $this->sheetRows();
        $sheet = $this->sheetSource();
        $this->tabs['Orders'][0][1] = 'Order Status';
        $run = $this->getRow($sheet, 'Waybill', 'WB-200', ['Status' => 'saved status']);
        $this->assertSame(['failed', 'Get row failed: Column "Status" is not in row 1 of the tab (renamed or removed?)'], self::out($run));
        $this->assertNull($this->field('saved status'));

        $tab = $this->sheetSource('Old tab', 'Old');
        $this->assertSame(['failed', 'Get row failed: The tab "Old tab" was not found (renamed?)'], self::out($this->getRow($tab, 'Waybill', 'WB-200', [])));

        // An API field whose path is not in the answer item is blank; a mapping to a field the source no longer has fails.
        $this->apiFake([['waybill' => 'JT9']]);
        $run = $this->getRow($this->apiSource(), 'waybill', 'JT9', ['status' => 's']);
        $this->assertSame('found', self::out($run)[0]);
        $this->assertSame('', $this->field('s'));
    }
}
