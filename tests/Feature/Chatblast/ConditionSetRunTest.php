<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 328: ang takbo ng "Condition + Set field". Ang unang tugmang row: Set field (isang exit na "set" para sa lahat) o
 * sariling exit (exit_<id>); walang tugma = "no". Ang tugma at ang set ay gaya ng Condition at ng Set field box.
 */
class ConditionSetRunTest extends ChatblastTestCase
{
    private const PSID = 7001;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
        ]]);
        Http::preventStrayRequests();
    }

    private static function set(string $variable, string $value, string $field, string $text, string $rule = 'is'): array
    {
        return ['id' => 'set' . substr(md5($variable . $rule . $value . $field . $text), 0, 6), 'variable' => $variable, 'rule' => $rule, 'value' => $value,
            'then' => 'set', 'field' => $field, 'text' => $text];
    }

    private static function exit(string $id, string $variable, string $value, string $rule = 'is'): array
    {
        return ['id' => $id, 'variable' => $variable, 'rule' => $rule, 'value' => $value, 'then' => 'exit', 'field' => '', 'text' => ''];
    }

    /** Start → n2 (ang box) → set: n3 (ipinapadala ang field), exit_proceed1: n4, no: n5 (ang mga port na mayroon lang). */
    private function graph(array $rows, array $wires = ['set' => 'n3', 'exit_proceed1' => 'n4', 'no' => 'n5']): array
    {
        $has = ['no' => true];
        foreach ($rows as $r) $has[$r['then'] === 'exit' ? 'exit_' . $r['id'] : 'set'] = true;
        $edges = [['from' => 'n1', 'port' => 'next', 'to' => 'n2']];
        foreach (array_intersect_key($wires, $has) as $port => $to) $edges[] = ['from' => 'n2', 'port' => $port, 'to' => $to];
        $send = fn (string $id, string $text) => ['id' => $id, 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => $text]]]];

        return ['nodes' => [['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'condition_set', 'config' => ['rows' => $rows]],
            $send('n3', '{{Address Question}}'), $send('n4', 'own exit'), $send('n5', 'no match')], 'edges' => $edges];
    }

    /** Start → Condition n2 (isang row) na walang kasunod. */
    private static function condition(string $variable, string $rule, string $value): array
    {
        return ['nodes' => [['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'condition', 'config' => ['rows' => [['variable' => $variable, 'rule' => $rule, 'value' => $value]]]]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]];
    }

    private function go(array $graph, array $botfields = [], string $input = 'Hi', array $order = []): FlowRun
    {
        $run = new FlowRun(1, FlowGraph::clean($graph), 'Page Uno', '1001', $botfields, new CustomerFields(1001, self::PSID), null, $input, 'Ana Cruz', '2026-11-30 10:00');
        if ($order) $run->orderVars = $order; // ang mga order_* ng takbo (OrderVars), gaya ng nabasa na
        $run = app(FlowEngine::class)->run($run, new TestOutbox());
        $this->assertNull($run->stopped);

        return $run;
    }

    private function field(string $key): ?string
    {
        return (new CustomerFields(1001, self::PSID))->get($key);
    }

    private static function texts(FlowRun $run): array
    {
        return array_map(fn ($s) => $s['messages'][0]['text'], $run->sends);
    }

    private static function port(FlowRun $run): ?string
    {
        return array_column($run->path, 'port', 'node')['n2'] ?? null;
    }

    public function test_S_328_1_1_a_set_row_sets_the_field_with_placeholders_filled_and_the_next_send_sends_it(): void
    {
        $run = $this->go($this->graph([self::set('status', 'missing', 'Address_Question', 'Hi {{first_name}}, anong {{part}} po?')]), ['status' => 'MISSING', 'part' => 'barangay']);

        $this->assertSame('set', self::port($run));
        $this->assertSame('Hi Ana, anong barangay po?', $this->field('address question'));
        $this->assertSame(['Hi Ana, anong barangay po?'], self::texts($run));
    }

    public function test_S_328_1_2_an_own_exit_row_leaves_by_its_exit_and_changes_no_field(): void
    {
        (new CustomerFields(1001, self::PSID))->set('address question', 'old');
        // Ang field at text na naiwan sa row (dating Set field) ay walang epekto.
        $row = ['field' => 'address question', 'text' => 'must not be set'] + self::exit('proceed1', 'status', 'PROCEED');
        $run = $this->go($this->graph([$row, self::set('status', 'missing', 'address question', 'ask')]), ['status' => 'proceed']);

        $this->assertSame('exit_proceed1', self::port($run));
        $this->assertSame(['own exit'], self::texts($run));
        $this->assertSame([], $run->fields->changes);
        $this->assertSame('old', $this->field('address question'));
    }

    public function test_S_328_1_3_no_match_leaves_by_no_and_the_earlier_value_stays(): void
    {
        $graph = $this->graph([self::exit('proceed1', 'status', 'PROCEED'), self::set('status', 'missing', 'address question', 'ask')]);
        $this->go($graph, ['status' => 'missing']);
        $run = $this->go($graph, ['status' => 'something else']);

        $this->assertSame('no', self::port($run));
        $this->assertSame(['no match'], self::texts($run));
        $this->assertSame([], $run->fields->changes);
        $this->assertSame('ask', $this->field('address question'));
        $this->assertSame('no', self::port($this->go($this->graph([]), ['status' => 'x'])), 'a box with no rows');
    }

    public function test_S_328_1_4_the_first_of_two_matching_rows_wins_in_both_mixes(): void
    {
        $set = self::set('status', 'both', 'address question', 'set first');
        $exit = self::exit('proceed1', 'status', 'bo', 'contains');

        $run = $this->go($this->graph([$exit, $set]), ['status' => 'both']);
        $this->assertSame(['exit_proceed1', null], [self::port($run), $this->field('address question')], 'exit before set');

        $run = $this->go($this->graph([$set, $exit]), ['status' => 'both']);
        $this->assertSame(['set', 'set first'], [self::port($run), $this->field('address question')], 'set before exit');

        $this->go($this->graph([$set, self::set('status', 'bo', 'address question', 'set second', 'contains')]), ['status' => 'both']);
        $this->assertSame('set first', $this->field('address question'), 'only the first set row sets');
    }

    /** @return array<string, array{0: string, 1: array<int, array{0: string, 1: string}>}> rule => [rule, [[subject, value], …]] */
    public static function rules(): array
    {
        $cases = [
            'is' => [['Yes', ' yes '], ['Yes', 'no'], ['', '']],
            'is_not' => [['Yes', 'no'], ['Yes', 'YES'], ['', '']],
            'contains' => [['magkano po', 'KANO'], ['magkano po', 'saan'], ['magkano', '']],
            'contains_any' => [['magkano po', "saan\nkano"], ['magkano po', 'saan, kailan'], ['x', '']],
            'not_contains' => [['magkano', 'saan'], ['magkano', 'kano'], ['magkano', '']],
            'starts_with' => [['LOOP 1', 'loop'], ['LOOP 1', '1'], ['LOOP', '']],
            'regex' => [['order 12', '^order\s\d+$'], ['order x', '^order\s\d+$'], ['a~b', 'a~b'], ['x', '(broken'], ['x', '']],
            'is_empty' => [['', 'ignored'], ['x', '']],
            'is_not_empty' => [['x', ''], ['  ', '']],
            'gt' => [['P1,200', '999'], ['5', '5'], ['abc', '1']],
            'lt' => [['5', 'P10'], ['10', '5'], ['', '5']],
            'has_phone' => [['Ana 09171234567', ''], ['price 499', '']],
        ];
        $out = [];
        foreach ($cases as $rule => $inputs) $out[$rule] = [$rule, $inputs];

        return $out;
    }

    #[DataProvider('rules')]
    public function test_S_328_1_5_every_rule_matches_as_the_condition_box_does(string $rule, array $inputs): void
    {
        $seen = [];
        foreach ($inputs as [$subject, $value]) {
            $vars = ['subject' => $subject, 'target' => $value];
            $hit = self::port($this->go(self::condition('{{subject}}', $rule, '{{target}}'), $vars)) === 'row_1';
            $seen[(int) $hit] = true;
            foreach ([self::set('{{subject}}', '{{target}}', 'f', 'x', $rule), self::exit('proceed1', '{{subject}}', '{{target}}', $rule)] as $row) {
                $run = $this->go($this->graph([$row]), $vars);
                $own = $row['then'] === 'set' ? 'set' : 'exit_proceed1';
                $this->assertSame($hit ? $own : 'no', self::port($run), "{$rule}: [{$subject}] against [{$value}], {$row['then']} row");
            }
        }
        $this->assertCount(2, $seen, 'the inputs cover a match and a no match');
    }

    public function test_S_328_1_5_the_data_set_covers_every_rule(): void
    {
        $this->assertContains('condition_set', FlowGraph::TYPES);
        $this->assertSame(array_keys(FlowGraph::RULES), array_keys(self::rules()));
    }

    public function test_S_328_1_6_a_set_row_with_no_field_sets_nothing_and_an_unwired_exit_ends_the_run(): void
    {
        $run = $this->go($this->graph([self::set('status', 'x', ' _ ', 'must not be set')]), ['status' => 'x']);
        $this->assertSame('set', self::port($run));
        $this->assertSame([], $run->fields->changes);
        $this->assertSame([], array_values(array_filter($run->events, fn ($e) => $e['type'] === 'field')));

        // Walang wire: tapos ang takbo, gaya ng exit ng Condition na walang wire.
        $reason = fn (FlowRun $r) => last($r->events)['detail']['reason'];
        $plain = $this->go(self::condition('status', 'is', 'x'), ['status' => 'x']);
        $this->assertSame('no next step', $reason($plain));
        foreach (['exit_proceed1' => self::exit('proceed1', 'status', 'x'), 'set' => self::set('status', 'x', 'f', 'y')] as $port => $row) {
            $unwired = $this->go($this->graph([$row], []), ['status' => 'x']);
            $this->assertSame([$port, ['n1', 'n2'], 'no next step'], [self::port($unwired), array_column($unwired->path, 'node'), $reason($unwired)]);
        }
    }

    private const ASK = [
        'barangay' => 'anong barangay po kayo?',
        'city' => 'anong bayan o lungsod po kayo?',
        'province' => 'anong probinsya po kayo?',
        'address_line' => 'pakibigay po ng purok, kalye o landmark.',
        'full_address' => 'pakibigay po ng buong address ninyo.',
        'barangay_address_line' => 'anong barangay at purok po kayo?',
        'city_address_line' => 'anong bayan at purok po kayo?',
        'province_address_line' => 'anong probinsya at purok po kayo?',
        'full_address_address_line' => 'pakibigay po ng buong address at landmark.',
    ];

    public function test_S_328_1_7_replay_the_owners_address_question_flow(): void
    {
        $rows = [self::exit('proceed1', 'order_status', 'PROCEED')];
        foreach (self::ASK as $part => $text) $rows[] = self::set('order_missing', $part, 'address question', 'Salamat po {{first_name}}! ' . $text);
        $graph = $this->graph($rows);
        $graph['nodes'][2]['config'] += ['wait' => true, 'save_to' => 'ADDRESS REPLY', 'skip_after' => ['amount' => 15, 'unit' => 'minutes']];
        $graph['edges'][] = ['from' => 'n3', 'port' => 'reply', 'to' => 'n2'];
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php']);

        $order = fn (string $status, string $missing) => ['order_status' => $status, 'order_missing' => $missing];
        $say = fn (string $part) => ['Salamat po Ana! ' . self::ASK[$part]];
        $parts = array_keys(self::ASK);
        $this->assertCount(9, $parts);

        foreach ($parts as $i => $part) {
            (new CustomerFields(1001, self::PSID))->clearAll();
            // Unang pasok: ang sariling tanong ng kulang na bahagi, saka naghihintay.
            $first = $this->go($graph, [], 'order po', $order('CANNOT PROCEED', $part));
            $this->assertSame($say($part), self::texts($first), $part);
            $this->assertSame('1:n3', $this->field(CustomerFields::WAIT), $part);

            // Ang sagot ay bumabalik sa box: ibang bahagi na ang kulang, kaya ang bagong tanong ang ipinapadala, hindi ang una.
            $next = $parts[($i + 1) % 9];
            $second = $this->go($graph, [], 'Brgy. Uno', $order('CANNOT PROCEED', $next));
            $this->assertSame(['n3', 'n2', 'n3'], array_column($second->path, 'node'), $part);
            $this->assertSame($say($next), self::texts($second), $part . ' then ' . $next);
            $this->assertSame('Brgy. Uno', $this->field('address reply'));

            // PROCEED na: ang sariling exit nito, at hindi nagbabago ang field.
            $third = $this->go($graph, [], 'Purok 2', $order('PROCEED', ''));
            $this->assertSame(['exit_proceed1', ['own exit']], [self::port($third), self::texts($third)]);
            $this->assertSame($say($next)[0], $this->field('address question'));
        }
        $this->assertSame(['no match'], self::texts($this->go($graph, [], 'hello', $order('CANNOT PROCEED', ''))), 'nothing missing and not PROCEED');
    }

    public function test_S_328_3_1_the_condition_event_then_the_field_event_in_the_form_of_the_two_boxes(): void
    {
        $detail = fn (FlowRun $run) => array_map(fn ($e) => [$e['type'], $e['node'], array_diff_key($e['detail'], ['run' => 1])],
            array_values(array_filter($run->events, fn ($e) => in_array($e['type'], ['condition', 'field'], true))));
        $set = fn (string $node) => ['field', $node, ['op' => 'set', 'field' => 'address question', 'value' => 'Hi Ana']];

        // Ang parehong gawa gamit ang dalawang box: Condition n2, saka Set field n3.
        $two = self::condition('status', 'is', 'missing');
        $two['nodes'][] = ['id' => 'n3', 'type' => 'set', 'config' => ['ops' => [['op' => 'set', 'field' => 'Address Question', 'value' => 'Hi {{first_name}}']]]];
        $two['edges'][] = ['from' => 'n2', 'port' => 'row_1', 'to' => 'n3'];
        $this->assertSame([['condition', 'n2', ['result' => 'row 1']], $set('n3')], $detail($this->go($two, ['status' => 'missing'])));

        $one = $this->graph([self::exit('proceed1', 'status', 'PROCEED'), self::set('status', 'missing', 'Address Question', 'Hi {{first_name}}')]);
        $this->assertSame([['condition', 'n2', ['result' => 'row 2']], $set('n2')], $detail($this->go($one, ['status' => 'missing'])));
        $this->assertSame([['condition', 'n2', ['result' => 'row 1']]], $detail($this->go($one, ['status' => 'proceed'])));
        $this->assertSame([['condition', 'n2', ['result' => 'no']]], $detail($this->go($one, ['status' => 'other'])));
    }
}
