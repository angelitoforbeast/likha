<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\Chatbot\FlowRun;
use App\Services\OrderEncode\Conversation;
use App\Services\OrderEncode\EncodeWait;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\FlowHook;
use App\Services\OrderEncode\Input;
use App\Services\OrderEncode\OrderMissing;
use App\Services\OrderEncode\OrderVars;
use App\Services\OrderEncode\Upload;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 335, S-335.2: every order_encodes read that a chatbot reply waits for, called through its real method on one
 * seeded set. It finds the same rows with and without the new indexes, and its plan searches through one of them. The
 * SQL is the one the method ran (the query log), so a changed query is checked too.
 *
 * order_missing and FlowEncode::inFlight() came with spec 315. Code without it gives no order_missing, and a reply waits
 * for busy(), which runs the same read itself. Every other read and expected value is the same with and without it.
 */
class OrderEncodesReadsTest extends UploadEncodeTestCase
{
    private const MACRO = 'order_encodes_macro_output_id';
    private const BY_PSID = 'order_encodes_psid';
    private const FLOW = 5;
    private const ANA = self::PSID;   // several encodes of her row
    private const BEN = 7002;         // the same run id as Ana
    private const CARA = 7003;        // a row without an encode
    private const DAN = 7004;         // an older encode still running
    private const NEW = 7009;         // no row and no encode
    private const SAME_RUN = 'aaaa1111';

    /** @var array<string, int> the seeded rows and encodes by name */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-23 10:15:00', 'Asia/Manila'));
        $this->indexes()->up();
        $this->seedEncodes();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function indexes(): Migration
    {
        return require database_path('migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php');
    }

    private function encode(string $name, array $attrs): void
    {
        $this->ids[$name] = OrderEncode::create($attrs + [
            'page' => self::PAGE, 'psid' => self::ANA, 'chat_id' => 13, 'flow_id' => self::FLOW, 'run_id' => bin2hex(random_bytes(4)),
            'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders', 'row_number' => null, 'mode' => 'live', 'status' => 'done',
            'macro_output_id' => null, 'input' => [],
        ])->id;
    }

    private function seedEncodes(): void
    {
        $address = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => 'Blk 5 Lot 3'];
        foreach (['ana' => self::ANA, 'ben' => self::BEN, 'cara' => self::CARA, 'dan' => self::DAN] as $name => $psid) {
            $this->ids["row_$name"] = $this->existing($address + ['botcake_psid' => (string) $psid])->id;
        }
        ['row_ana' => $ana, 'row_ben' => $ben, 'row_dan' => $dan] = $this->ids;

        // Other orders around them, so that a walk of the table is not free.
        $filler = [];
        for ($i = 1; $i <= 300; $i++) {
            $filler[] = ['page' => $i % 3 ? self::PAGE : 'Page Dos', 'psid' => 9000 + $i, 'flow_id' => self::FLOW, 'run_id' => sprintf('%08x', $i), 'spreadsheet_id' => 'flow-node',
                'tab' => 'All Orders', 'mode' => $i % 4 ? 'live' : 'shadow', 'status' => 'done', 'macro_output_id' => $i % 5 ? 50000 + $i : null,
                'input' => json_encode(['node' => 'n2', 'upload' => 'insert', 'fields' => ['input' => 'x']]), 'outputs' => json_encode(['final' => '✅']),
                'created_at' => now()->subDays($i % 10), 'updated_at' => now()->subDays($i % 10)];
        }
        DB::table('order_encodes')->insert($filler);

        // Ana: a finished upload, two encodes of it, then newer encodes that the reads must pass over.
        $this->encode('ana_upload', ['run_id' => self::SAME_RUN, 'macro_output_id' => $ana, 'status' => 'done',
            'input' => ['row' => $this->cell('una'), 'node' => 'n2', 'upload' => 'insert', 'fields' => ['input' => 'una', 'cxd' => '']],
            'outputs' => ['final' => 'Barangay', 'proceed' => false]]);
        $this->encode('ana_second', ['run_id' => self::SAME_RUN, 'macro_output_id' => $ana, 'status' => 'done',
            'input' => ['row' => $this->cell("una\nikalawa"), 'node' => 'n5', 'upload' => 'encode', 'fields' => ['input' => 'ikalawa', 'cxd' => '']],
            'outputs' => ['final' => '✅', 'hold' => ['rule' => 'R5'], 'proceed' => false]]);
        $this->encode('ana_shadow', ['run_id' => self::SAME_RUN, 'macro_output_id' => $ana, 'mode' => 'shadow', 'status' => 'done',
            'input' => ['node' => 'n7', 'upload' => 'insert', 'fields' => ['input' => 'shadow']], 'outputs' => ['final' => 'Barangay']]);
        $this->encode('ana_import', ['psid' => null, 'run_id' => null, 'macro_output_id' => $ana, 'mode' => 'import', 'status' => 'queued', 'input' => ['fields' => ['input' => 'import']]]);
        $this->encode('ana_done_without_outputs', ['macro_output_id' => $ana, 'status' => 'done', 'input' => ['node' => 'n2']]);
        $this->encode('ana_failed', ['macro_output_id' => $ana, 'status' => 'failed', 'input' => ['row' => $this->cell("una\nikalawa\nikatlo")]]);
        // The same run: no macro_output_id (the sheet and Encode order steps), and another flow.
        $this->encode('ana_no_row', ['run_id' => self::SAME_RUN, 'status' => 'failed', 'input' => ['row' => $this->cell("una\nikalawa\nikatlo"), 'node' => 'n9', 'upload' => 'insert', 'sheet_written' => true]]);
        $this->encode('ana_other_flow', ['run_id' => self::SAME_RUN, 'flow_id' => 6, 'macro_output_id' => $ana, 'status' => 'failed',
            'input' => ['row' => $this->cell("una\nikalawa\nikatlo"), 'node' => 'n11', 'upload' => 'insert']]);
        // The same run id for another customer, and for a row with no customer.
        $this->encode('ben_upload', ['psid' => self::BEN, 'run_id' => self::SAME_RUN, 'macro_output_id' => $ben, 'status' => 'uploaded',
            'input' => ['row' => $this->cell('kay Ben'), 'node' => 'n3', 'upload' => 'insert', 'fields' => ['input' => 'kay Ben', 'cxd' => ''], 'sheet_written' => true]]);
        $this->encode('nobody', ['psid' => null, 'run_id' => self::SAME_RUN, 'status' => 'queued', 'input' => ['node' => 'n12', 'upload' => 'insert']]);
        // Dan: the newest encode is finished, the one before it still runs; a queued one is older than the five that are read.
        $this->encode('dan_too_old', ['psid' => self::DAN, 'macro_output_id' => $dan, 'status' => 'queued']);
        foreach ([1, 2, 3] as $n) $this->encode("dan_done_$n", ['psid' => self::DAN, 'macro_output_id' => $dan, 'status' => 'done', 'outputs' => ['final' => '✅']]);
        $this->encode('dan_running', ['psid' => self::DAN, 'macro_output_id' => $dan, 'status' => 'queued', 'input' => ['encode' => ['started_at' => '2026-10-23 10:14:00']]]);
        $this->encode('dan_done', ['psid' => self::DAN, 'macro_output_id' => $dan, 'status' => 'done', 'outputs' => ['final' => '✅']]);
    }

    /** The A..H cells of an order whose messages are $input. */
    private function cell(string $input): array
    {
        return $this->withCxd('', [4 => $input]);
    }

    private function run335(int $psid, ?string $runId, int $flow = self::FLOW): FlowRun
    {
        $run = new FlowRun($flow, [], self::PAGE, self::PAGE_ID, [], $this->fields($psid), 13, '', 'Ana Cruz', '2026-10-23 10:15');
        $run->runId = $runId;

        return $run;
    }

    /** FlowEncode::orderFor() of the customer's row: the encode it continues from, as its id or its conversation. */
    private function orderFor(int $psid, int $rowId): array
    {
        $o = (new \ReflectionMethod(FlowEncode::class, 'orderFor'))->invoke(app(FlowEncode::class), $this->run335($psid, 'ffff0000'), 'n5', MacroOutput::findOrFail($rowId));

        return [$o->exists ? $o->id : null, $o->input['fields']['input'] ?? null];
    }

    /** Conversation::build() of a new order of the customer: the messages it reads. */
    private function conversation(int $psid, string $input, ?int $linkedRow = null): string
    {
        $o = new OrderEncode(['page' => self::PAGE, 'psid' => $psid, 'macro_output_id' => $linkedRow, 'input' => $linkedRow ? ['linked' => true] : []]);
        $o->id = 1000000;

        return app(Conversation::class)->build($o, Input::fromRow($this->cell($input)))->get('input');
    }

    /**
     * Does the code give order_missing, and does it have FlowEncode::inFlight()? Each must be there exactly when its own
     * spec 315 class is, so one that is lost by mistake fails here and does not just leave its checks out.
     * @return array{0: bool, 1: bool}
     */
    private function spec315(): array
    {
        $missing = in_array('order_missing', OrderVars::NAMES, true);
        $inFlight = method_exists(FlowEncode::class, 'inFlight');
        $this->assertSame(class_exists(OrderMissing::class), $missing, 'order_missing is in OrderVars::NAMES exactly when OrderMissing exists');
        $this->assertSame(class_exists(EncodeWait::class), $inFlight, 'FlowEncode has inFlight() exactly when EncodeWait exists');

        return [$missing, $inFlight];
    }

    /**
     * The reads, with what each must find and the index and columns its plan must search. "in id order": the index alone gives the
     * newest row, with no sort step. An id is written as the name it was seeded with.
     * @return array<string, array{0: \Closure, 1: mixed, 2: array<int, array{0: string, 1: bool}>}>
     */
    private function reads(): array
    {
        [$hasMissing, $hasInFlight] = $this->spec315();
        $row = fn (string $name) => $this->ids["row_$name"];
        $name = fn (?int $id) => $id === null ? null : array_search($id, array_filter($this->ids, fn ($k) => !str_starts_with($k, 'row_'), ARRAY_FILTER_USE_KEY), true);
        $vars = fn (int $psid) => array_values(array_intersect_key(OrderVars::read(self::PAGE, (string) $psid), ['order_hold_reason' => 1, 'order_missing' => 1, 'order_encode_state' => 1]));
        $values = fn (string $reason, string $missing, string $state) => $hasMissing ? [$reason, $missing, $state] : [$reason, $state];
        $macro = ['INDEX ' . self::MACRO . " (macro_output_id=?", true];
        $macroIds = ['COVERING INDEX ' . self::MACRO . " (macro_output_id=? AND rowid<?)", true]; // only the ids
        $byId = ["INTEGER PRIMARY KEY (rowid=?)", true]; // then the rows by id
        $run = ['INDEX ' . self::BY_PSID . " (psid=?)", true]; // the rows of one customer, then the run, the flow and the step among them
        $psid = ['INDEX ' . self::BY_PSID . " (psid=? AND rowid<?)", true]; // no sort on SQLite; the plan MySQL picks is not checked here

        return [
            // OrderVars::read() (the newest live encode) and its hold reason (the newest live one that is done and has outputs).
            'order variables, several encodes' => [fn () => $vars(self::ANA), $values('duplicate', '', 'failed'), [$macro, $macro]],
            'order variables, one encode' => [fn () => $vars(self::BEN), $values('', '', 'none'), [$macro, $macro]],
            'order variables, no encode' => [fn () => $vars(self::CARA), $values('', '', 'none'), [$macro, $macro]],
            'order variables, the newest encode wins' => [fn () => $vars(self::DAN), $values('other', '', 'done'), [$macro, $macro]],
            // FlowEncode::orderFor(): the newest live encode with a conversation, or the row's own text.
            'orderFor, several encodes' => [fn () => $this->orderFor(self::ANA, $row('ana')), [null, 'ikalawa'], [$macro]],
            'orderFor, an upload not yet encoded' => [fn () => $name($this->orderFor(self::BEN, $row('ben'))[0]), 'ben_upload', [$macro]],
            'orderFor, no encode' => [fn () => $this->orderFor(self::CARA, $row('cara')), [null, ''], [$macro]],
            'orderFor, encodes without a conversation' => [fn () => $this->orderFor(self::DAN, $row('dan')), [null, ''], [$macro]],
            // FlowEncode::inFlight() when the code has it, and busy(): the same read, but busy() only says whether there is one.
            ...($hasInFlight ? [
                'inFlight, several encodes' => [fn () => $name(FlowEncode::inFlight($row('dan'))?->id), 'dan_running', [$macro]],
                'inFlight, other modes and finished encodes' => [fn () => $name(FlowEncode::inFlight($row('ana'))?->id), null, [$macro]],
            ] : []),
            'busy, other modes and finished encodes' => [fn () => FlowEncode::busy($row('ana')), false, [$macro]],
            'busy, no encode' => [fn () => FlowEncode::busy($row('cara')), false, [$macro]],
            'busy, running' => [fn () => FlowEncode::busy($row('dan')), true, [$macro]],
            // FlowHook::hasNode(): this customer, run, flow and step.
            'hasNode, found without a macro_output_id' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, self::SAME_RUN), 'n9'), true, [$run]],
            'hasNode, the same run id of another customer' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, self::SAME_RUN), 'n3'), false, [$run]],
            'hasNode, the same run id without a customer' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, self::SAME_RUN), 'n12'), false, [$run]],
            'hasNode, shadow only' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, self::SAME_RUN), 'n7'), false, [$run]],
            'hasNode, another flow' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, self::SAME_RUN), 'n11'), false, [$run]],
            'hasNode, another run' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, 'ffff0000'), 'n9'), false, [$run]],
            'hasNode, no run id' => [fn () => app(FlowHook::class)->hasNode($this->run335(self::ANA, null), 'n9'), false, []],
            // Upload::ofRun(): the newest upload of this run with a row, of any step or of one step.
            'ofRun, several uploads' => [fn () => $name(Upload::ofRun($this->run335(self::ANA, self::SAME_RUN))?->id), 'ana_second', [$run]],
            'ofRun, one step' => [fn () => $name(Upload::ofRun($this->run335(self::ANA, self::SAME_RUN), 'n2')?->id), 'ana_upload', [$run]],
            'ofRun, a step without a row' => [fn () => $name(Upload::ofRun($this->run335(self::ANA, self::SAME_RUN), 'n9')?->id), null, [$run]],
            'ofRun, the same run id of another customer' => [fn () => $name(Upload::ofRun($this->run335(self::BEN, self::SAME_RUN))?->id), 'ben_upload', [$run]],
            'ofRun, another flow' => [fn () => $name(Upload::ofRun($this->run335(self::ANA, self::SAME_RUN, 6))?->id), 'ana_other_flow', [$run]],
            'ofRun, no match' => [fn () => $name(Upload::ofRun($this->run335(self::NEW, self::SAME_RUN))?->id), null, [$run]],
            // Conversation::build(): the customer's previous live order, and the last encode of the linked row (any mode).
            'conversation, the messages after the previous order' => [fn () => $this->conversation(self::ANA, "una\nikalawa\nikatlo\nikaapat"), 'ikaapat', [$psid, $byId]],
            'conversation, no previous order' => [fn () => $this->conversation(self::NEW, "una\nikalawa"), "una\nikalawa", [$psid]],
            'conversation, joined to the linked row' => [fn () => $this->conversation(self::ANA, "una\nikalawa\nikatlo\nikaapat", $row('ana')), "import\nikaapat", [$psid, $byId, $macroIds, $byId]],
            'conversation, a linked row without an encode' => [fn () => $this->conversation(self::CARA, 'una', $row('cara')), 'una', [$psid, $macroIds]],
        ];
    }

    /** @return array{0: mixed, 1: array<int, array{query: string, bindings: array}>} the result and the order_encodes reads it ran */
    private function logged(\Closure $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $read();
        DB::disableQueryLog();

        return [$result, array_values(array_filter(DB::getQueryLog(), fn ($q) => preg_match('/\bfrom "order_encodes"/', $q['query'])))];
    }

    /** @return array<int, array> the rows each logged read gives, in the order given */
    private function rows(array $queries): array
    {
        return array_map(fn ($q) => array_map(fn ($r) => (array) $r, DB::select($q['query'], $q['bindings'])), $queries);
    }

    public function test_S_335_2_1_every_read_a_reply_waits_for_finds_the_same_rows_with_and_without_the_indexes(): void
    {
        $with = [];
        foreach ($this->reads() as $what => [$read, $expected]) {
            [$result, $queries] = $this->logged($read);
            $this->assertSame($expected, $result, $what);
            $with[$what] = $this->rows($queries);
        }

        $this->indexes()->down();
        foreach ($this->reads() as $what => [$read, $expected]) {
            [$result, $queries] = $this->logged($read);
            $this->assertSame($expected, $result, "$what, without the indexes");
            $this->assertSame($this->rows($queries), $with[$what], "$what: the same rows in the same order");
        }
    }

    public function test_S_335_2_1_sheet_done_gives_the_same_answer_with_and_without_the_indexes(): void
    {
        // Ana: the order written to the sheet failed and has no row. Ben: it is linked to his open row of today.
        // Cara and the new customer: nothing was written. Dan: a written order still queued (a double tap).
        $this->encode('dan_written', ['psid' => self::DAN, 'status' => 'queued', 'input' => ['sheet_written' => true]]);
        $expected = [self::ANA => false, self::BEN => true, self::CARA => false, self::DAN => true, self::NEW => false];
        $answers = fn () => array_map(fn ($psid) => app(FlowHook::class)->sheetDone($this->run335($psid, 'ffff0000')), array_combine(array_keys($expected), array_keys($expected)));

        $this->assertSame($expected, $answers());
        $this->indexes()->down();
        $this->assertSame($expected, $answers());
    }

    public function test_S_335_2_2_every_read_a_reply_waits_for_searches_through_one_of_the_new_indexes(): void
    {
        $plans = [];
        foreach ($this->reads() as $what => [$read, , $indexes]) {
            [, $queries] = $this->logged($read);
            $this->assertCount(count($indexes), $queries, "$what: the order_encodes reads");
            foreach ($queries as $i => $q) {
                [$index, $inIdOrder] = $indexes[$i];
                $plan = implode(' | ', array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $q['query'], $q['bindings'])));
                $this->assertStringContainsString('SEARCH order_encodes USING ' . $index, $plan, "$what: $plan\n" . $q['query']);
                if ($inIdOrder) $this->assertStringNotContainsString('TEMP B-TREE', $plan, "$what: the index gives the id order: $plan");
                $plans[$plan] = true;
            }
        }
        $this->assertNotEmpty($plans);

        // Without the indexes the same reads walk the table: the check above would catch it.
        $this->indexes()->down();
        [, $queries] = $this->logged($this->reads()['busy, no encode'][0]);
        $plan = implode(' | ', array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $queries[0]['query'], $queries[0]['bindings'])));
        $this->assertStringContainsString('SCAN order_encodes', $plan);
    }

    public function test_S_335_2_2_sheet_done_reads_through_the_customer_or_the_page_and_date_index(): void
    {
        [, $queries] = $this->logged(fn () => app(FlowHook::class)->sheetDone($this->run335(self::ANA, 'ffff0000')));
        $this->assertCount(1, $queries);

        $plan = implode(' | ', array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $queries[0]['query'], $queries[0]['bindings'])));
        $this->assertMatchesRegularExpression('/SEARCH order_encodes USING INDEX (' . self::BY_PSID . '|order_encodes_page_created) \(/', $plan);
    }
}
