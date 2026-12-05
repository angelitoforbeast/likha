<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\TableApi;
use App\Services\Chatbot\TableInternal;
use App\Services\Chatbot\TableStep;
use App\Services\Chatbot\TableStepFailed;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

/**
 * Spec 355, amendment 355-1 (the independent review): one test per item, each failing on the code before its fix.
 */
class TableStepsReviewTest extends TableStepsTestCase
{
    private ?Process $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop(1);
        parent::tearDown();
    }

    /** A real local web server (fixtures/355/transfer-router.php) on a free port of 127.0.0.1. */
    private function server(): string
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $this->server = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixtures/355/transfer-router.php']);
        $this->server->start();
        for ($i = 0; $i < 100; $i++) {
            if ($c = @fsockopen('127.0.0.1', $port, $no, $err, 0.2)) {
                fclose($c);

                return 'http://127.0.0.1:' . $port;
            }
            usleep(100000);
        }
        $this->fail('the local server did not start: ' . $this->server->getErrorOutput());
    }

    /** The reason a transfer fails with, and the most memory it took on top of what was in use. */
    private static function transfer(string $url): array
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        try {
            $res = TableApi::transfer('GET', $url, [], null);
            $out = 'ok ' . $res['status'] . ' ' . strlen($res['body']);
        } catch (TableStepFailed $e) {
            $out = $e->getMessage();
        }

        return [$out, memory_get_peak_usage() - $base];
    }

    public function test_A1_1_on_a_real_transfer_a_compressed_answer_is_refused_and_a_long_one_is_cut_off_at_1_mb(): void
    {
        $base = $this->server();
        Http::allowStrayRequests(); // only for this test's own 127.0.0.1 server (the URL check is not in this path)
        $mb = 1048576;

        [$out, $mem] = self::transfer($base . '/ok');
        $this->assertStringStartsWith('ok 200 ', $out);

        [$out, $mem] = self::transfer($base . '/gzip');
        $this->assertSame('The answer is compressed (Content-Encoding), which a step does not take', $out);
        $this->assertLessThan(8 * $mb, $mem, 'the 50 MB inside the gzip is never expanded');

        [$out, $mem] = self::transfer($base . '/length');
        $this->assertSame('The answer is over 1 MB', $out);
        $this->assertLessThan(8 * $mb, $mem);

        $t = microtime(true);
        [$out, $mem] = self::transfer($base . '/long');
        $this->assertSame('The answer is over 1 MB', $out);
        $this->assertLessThan(8 * $mb, $mem, 'the body without a length stops at 1 MB + a little');
        $this->assertLessThan(8, microtime(true) - $t);

        // Item 7 on the same real transfer: a 404 page that is not JSON is a failure, not "no row".
        $this->assertSame([404, '<html><body>Not Found</body></html>'], array_values(TableApi::transfer('GET', $base . '/missing-html', [], null)));
    }

    private function nearRows(): string
    {
        $this->allowLeads();
        DB::table('leads')->insert(['code' => 'Lead 1', 'name' => 'the real one']);
        DB::table('leads')->insert(array_map(fn ($i) => ['code' => 'Lead 1-' . $i, 'name' => 'near ' . $i], range(0, 100)));

        return $this->tableSource('leads', 'Leads');
    }

    public function test_A1_2a_too_many_near_matches_fail_and_are_never_not_found_or_no_row(): void
    {
        $leads = $this->nearRows();
        $run = $this->step('get_row', ['source' => $leads, 'column' => 'code', 'value' => 'LEAD  1', 'match' => 'loose', 'save' => [['column' => 'name', 'field' => 'n']]]);
        $this->assertSame(['failed', 'Get row failed: ' . TableInternal::NEAR], self::out($run));
        $run = $this->step('update_row', ['source' => $leads, 'column' => 'code', 'value' => 'lead 1', 'match' => 'loose', 'values' => [['column' => 'note', 'value' => 'x']]]);
        $this->assertSame(['failed', 'Update row failed: ' . TableInternal::NEAR], self::out($run));
        $this->assertSame(0, DB::table('leads')->whereNotNull('note')->count());
        // The exact value still finds it.
        $this->assertSame('found', self::out($this->step('get_row', ['source' => $leads, 'column' => 'code', 'value' => 'Lead 1', 'save' => [['column' => 'name', 'field' => 'n']]]))[0]);
        $this->assertSame('the real one', $this->field('n'));
    }

    public function test_A1_2b_ignoring_case_needs_three_letters_on_our_tables(): void
    {
        $this->allowLeads();
        DB::table('leads')->insert(['code' => 'ab', 'name' => 'short']);
        $leads = $this->tableSource('leads', 'Leads');
        $run = $this->step('get_row', ['source' => $leads, 'column' => 'code', 'value' => ' A  B ', 'match' => 'loose', 'save' => [['column' => 'name', 'field' => 'n']]]);
        $this->assertSame(['failed', 'Get row failed: "Ignore case and extra spaces" needs at least 3 letters or digits on our tables'], self::out($run));
        $this->assertSame('found', self::out($this->step('get_row', ['source' => $leads, 'column' => 'code', 'value' => 'ab', 'save' => [['column' => 'name', 'field' => 'n']]]))[0], 'exact is fine');
    }

    public function test_A1_2c_upsert_on_our_tables_is_exact_only(): void
    {
        $leads = $this->nearRows();
        $config = ['source' => $leads, 'column' => 'code', 'value' => 'lead 1', 'match' => 'loose', 'values' => [['column' => 'name', 'value' => 'x']]];
        try {
            $this->graph('upsert_row', $config);
            $this->fail('a loose Upsert on our table was saved');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Upsert step n2: ' . TableStep::UPSERT_EXACT . '.', $e->getMessage());
        }
        // A graph saved before (or by hand) still never inserts a near duplicate.
        $graph = ['nodes' => [['id' => 'n1', 'type' => 'start', 'config' => []], ['id' => 'n2', 'type' => 'upsert_row', 'config' => FlowGraph::cleanConfig('upsert_row', $config)]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]];
        $this->assertSame(['failed', 'Upsert failed: ' . TableStep::UPSERT_EXACT], self::out($this->step('upsert_row', [], 'hi', false, self::PSID, null, $graph)));
        $this->assertSame(102, DB::table('leads')->count());
        // A sheet keeps both match modes.
        $this->tabs['Orders'] = [['Code', 'Name'], ['AB 1', 'x']];
        $this->assertSame('next', self::out($this->step('upsert_row', ['source' => $this->sheetSource(), 'column' => 'Code', 'value' => 'ab 1', 'match' => 'loose', 'values' => [['column' => 'Name', 'value' => 'y']]]))[0]);
        $this->assertSame([['Code', 'Name'], ['AB 1', 'y']], $this->tabs['Orders']);
    }

    public function test_A1_3_the_once_per_run_claim_lives_in_the_run_state_not_a_cache(): void
    {
        $this->allowLeads();
        $leads = $this->tableSource('leads', 'Leads');
        $config = ['source' => $leads, 'values' => [['column' => 'code', 'value' => 'R-1']]];
        $this->step('insert_row', $config, 'hi', false, self::PSID, 'runA0001');
        Cache::flush(); // a cache that dropped its keys (eviction, restart, clear)
        $again = $this->step('insert_row', $config, 'hi', false, self::PSID, 'runA0001');
        $this->assertSame(1, DB::table('leads')->count());
        $this->assertStringStartsWith('Already written in this run: Inserted row', self::out($again)[1]);
        $claims = json_decode((string) $this->field(TableStep::WRITES), true);
        $this->assertSame('done', $claims['1:runA0001:n2']['state']);

        // A flow that loops back to the step (and clears every field on the way) writes once.
        $graph = FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'insert_row', 'config' => ['source' => $leads, 'values' => [['column' => 'code', 'value' => 'LOOP']]]],
            ['id' => 'n3', 'type' => 'set', 'config' => ['ops' => [['op' => 'clear_all']]]]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'next', 'to' => 'n3'], ['from' => 'n3', 'port' => 'next', 'to' => 'n2']]]);
        $run = $this->step('insert_row', [], 'hi', false, 7002, null, $graph);
        $this->assertSame(1, DB::table('leads')->where('code', 'LOOP')->count());
        $this->assertGreaterThan(10, count(array_filter($run->path, fn ($p) => $p['node'] === 'n2')));

        // A write that failed lets a later pass try again.
        $this->allowLeads(['code', 'name', 'note'], ['name']);
        $bad = ['source' => $leads, 'values' => [['column' => 'name', 'value' => 'no code']]];
        $this->assertSame('failed', self::out($this->step('insert_row', $bad, 'hi', false, 7003, 'runB0001'))[0]);
        $this->allowLeads(['code', 'name', 'note'], ['code', 'name']);
        $this->assertSame('next', self::out($this->step('insert_row', ['source' => $leads, 'values' => [['column' => 'code', 'value' => 'C3']]], 'hi', false, 7003, 'runB0001'))[0]);
    }

    private function downApi(int &$calls, bool $lookupOnly = false): string
    {
        Http::fake(['api.example.com/*' => function () use (&$calls) {
            $calls++;
            if ($calls === 1000) return Http::response(['data' => [['waybill' => 'JT9']]]);
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
        }]);

        return $this->apiSource($lookupOnly ? ['lookup_only' => '1'] : []);
    }

    public function test_A1_4_the_pause_counts_streaks_any_answer_ends_one_and_test_runs_never_count(): void
    {
        $calls = 0;
        $answers = ['JT9' => true];
        Http::fake(['api.example.com/*' => function (\Illuminate\Http\Client\Request $r) use (&$calls) {
            $calls++;
            if (str_contains($r->url(), 'waybill=OK')) return Http::response(['data' => [['waybill' => 'OK']]]);
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
        }]);
        $api = $this->apiSource(['lookup_only' => '1']);
        $get = fn (string $v, bool $test = false) => self::out($this->step('get_row', ['source' => $api, 'column' => 'waybill', 'value' => $v], 'hi', $test))[1];

        // 4 failures, a found row (an answer), 4 failures: no pause (the answer ended the streak).
        for ($i = 0; $i < 4; $i++) $get('JT9');
        $this->assertStringStartsWith('Found item 1', $get('OK'));
        for ($i = 0; $i < 4; $i++) $get('JT9');
        $this->assertSame(9, $calls);
        $this->assertStringContainsString('did not answer', $get('JT9'), 'the 5th of the new streak is still called');
        $this->assertSame(10, $calls);
        $this->assertStringContainsString('paused', $get('JT9'));

        // A streak whose failures come 50 s apart still pauses (the window is per strike, not 60 s from the first).
        $this->travel(61)->seconds();
        $calls = 0;
        for ($i = 0; $i < 5; $i++) {
            $get('JT9');
            $this->travel(50)->seconds();
        }
        $this->assertSame(5, $calls);
        $this->assertStringContainsString('paused', $get('JT9'));

        // Failures more than 60 s apart never add up.
        $this->travel(61)->seconds();
        $calls = 0;
        for ($i = 0; $i < 6; $i++) {
            $get('JT9');
            $this->travel(61)->seconds();
        }
        $this->assertSame(6, $calls);

        // Test runs never strike: 6 failing Test lookups, then a live one is still called.
        $calls = 0;
        for ($i = 0; $i < 6; $i++) $get('JT9', true);
        $this->assertSame(6, $calls);
        $this->assertStringContainsString('did not answer', $get('JT9'));
        $this->assertSame(7, $calls);
    }

    public function test_A1_5_the_upsert_lookup_waits_5_s_for_a_lock_on_mysql_and_a_lock_timeout_is_failed(): void
    {
        $this->allowLeads();
        $db = new class(app(\App\Services\Chatbot\TableSettings::class), 'leads') extends TableInternal {
            public array $sql = [];
            public bool $locked = false;

            protected function driver(): string
            {
                return 'mysql';
            }

            protected function statement(string $sql): void
            {
                $this->sql[] = $sql;
            }

            protected function scalar(string $sql): mixed
            {
                $this->sql[] = $sql;

                return 50;
            }

            public function find(string $column, string $value, bool $loose, array $want, bool $oldest, bool $lock = false): array
            {
                if ($this->locked) throw new QueryException('mysql', 'select … for update', [], new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));

                return ['rows' => [], 'total' => 0];
            }
        };
        $values = ['update' => ['name' => ['text' => 'a']], 'insert' => ['code' => ['text' => 'K-1'], 'name' => ['text' => 'a']]];

        $this->assertSame('inserted', $db->upsert('code', 'K-1', false, 'newest', $values, fn ($f) => $f['rows'][0])[0]);
        $this->assertSame(['SELECT @@SESSION.innodb_lock_wait_timeout', 'SET SESSION innodb_lock_wait_timeout = 5', 'SET SESSION innodb_lock_wait_timeout = 50'], $db->sql);

        $db->sql = [];
        $db->locked = true;
        try {
            $db->upsert('code', 'K-2', false, 'newest', $values, fn ($f) => $f['rows'][0]);
            $this->fail('a lock timeout did not fail');
        } catch (TableStepFailed $e) {
            $this->assertSame(TableInternal::LOCKED, $e->getMessage());
        }
        $this->assertSame('SET SESSION innodb_lock_wait_timeout = 50', end($db->sql), 'put back after a failure too');
        $this->assertSame(1, DB::table('leads')->count());
    }

    public function test_A1_7_an_api_404_is_not_found_only_with_an_empty_or_json_body(): void
    {
        $api = $this->apiSource();
        $get = fn () => self::out($this->step('get_row', ['source' => $api, 'column' => 'waybill', 'value' => 'JT9']));
        Http::fake(['api.example.com/*' => Http::sequence()
            ->push('', 404)
            ->push(['error' => 'no such order'], 404)
            ->push('<html><body>404 Not Found</body></html>', 404, ['Content-Type' => 'text/html'])
            ->push('Not Found', 404)]);
        $this->assertSame('not_found', $get()[0]);
        $this->assertSame('not_found', $get()[0]);
        $this->assertSame(['failed', 'Get row failed: The API answered 404 with something that is not JSON (a wrong link?)'], $get());
        $this->assertSame('failed', $get()[0]);
    }

    public function test_A1_8_a_new_host_clears_the_saved_key(): void
    {
        $id = $this->apiSource();
        $form = ['name' => 'Courier API', 'method' => 'GET', 'fields' => 'waybill', 'auth_bearer' => '1'];
        // The same host, another path: the key stays.
        $this->assertNull($this->sources()->update($id, $form + ['url' => 'https://api.example.com/v2/orders?w={{value}}'], '', false, null)['error']);
        $this->assertSame(self::KEY, $this->sources()->find($id)['secret']);
        // Another host: the key is gone, and the screen says so.
        $this->actingAs($this->user());
        $this->post('/chatbot/table-steps/sources/' . $id, $form + ['url' => 'https://likha.example.com/orders?w={{value}}', 'key' => ''])
            ->assertSessionHas('status', 'Source saved. The link has a new host, so the key was removed: paste the key again.');
        $this->assertSame(['', ''], [$this->sources()->find($id)['secret'], $this->sources()->find($id)['last4']]);
        Http::fake(['likha.example.com/*' => Http::response(['data' => []])]);
        $this->step('get_row', ['source' => $id, 'column' => 'waybill', 'value' => 'JT9']);
        Http::assertSent(fn ($r) => !$r->hasHeader('Authorization'));
        // A new host with a new key keeps the new key.
        $this->assertNull($this->sources()->update($id, $form + ['url' => 'https://api.example.com/o'], 'tsk_new_key_5555', false, null)['error']);
        $this->assertSame('tsk_new_key_5555', $this->sources()->find($id)['secret']);
    }

    public function test_A1_9_a_table_whose_id_is_not_unique_cannot_be_allowed(): void
    {
        Schema::create('loose_ids', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->nullable();
            $t->string('code')->index();
        });
        Schema::create('unique_ids', function (Blueprint $t) {
            $t->unsignedBigInteger('id');
            $t->unique('id');
            $t->string('code')->index();
        });
        $this->assertSame('This table\'s id is not its primary key or a unique index, so a step cannot use it.', $this->settings()->saveTable('loose_ids', ['code'], [], null));
        app(\App\Services\PageSettings::class)->set('_all', 'table_steps', 'table.loose_ids', '{"read": ["code"], "write": []}', false, null, true);
        $this->assertNull($this->settings()->table('loose_ids'), 'not even with a row saved by hand');
        $this->assertNull($this->settings()->saveTable('unique_ids', ['code'], [], null));
        $this->assertNotNull($this->settings()->table('unique_ids'));
    }

    public function test_A1_10_a_sheet_update_or_upsert_reads_the_tab_once(): void
    {
        $this->tabs['Leads'] = [['Code', 'Name'], ['L-1', 'Ana']];
        $sheet = $this->sheetSource('Leads', 'Leads sheet');
        $this->step('update_row', ['source' => $sheet, 'column' => 'Code', 'value' => 'L-1', 'values' => [['column' => 'Name', 'value' => 'Bea']]]);
        $this->assertSame([1, 1], [$this->google['rows'], $this->google['cells']]);
        $this->step('upsert_row', ['source' => $sheet, 'column' => 'Code', 'value' => 'L-2', 'values' => [['column' => 'Name', 'value' => 'Cy']]], 'hi', false, 7002);
        $this->assertSame([2, 1], [$this->google['rows'], $this->google['append']]);
        $this->assertSame([['Code', 'Name'], ['L-1', 'Bea'], ['L-2', 'Cy']], $this->tabs['Leads']);
    }
}
