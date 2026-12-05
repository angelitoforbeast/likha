<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotSheet;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TableSettings;
use App\Services\Chatbot\TableSources;
use App\Services\Chatbot\TestOutbox;
use App\Services\Chatbot\WebhookHosts;
use Google\Service\Exception as GoogleException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 355: the harness of the table step tests. A fake Google (tabs held here, the apostrophe rule of USER_ENTERED, the
 * calls counted, refusals on demand), fixed DNS answers for the API links, our tables with the production columns the
 * seed names (and an index on macro_output.waybill, as in production), and a runner of one step from Start.
 */
abstract class TableStepsTestCase extends ChatblastTestCase
{
    protected const SHEET = '1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789';
    protected const KEY = 'tsk_live_secret_key_9876';
    protected const PSID = 7001;

    /** @var array<string, array<int, array<int, string>>> tab => rows (row 1 = the names), as Google shows them */
    public array $tabs = [];
    /** @var array<int, array{0: string, 1: string, 2: mixed}> every write as sent: [call, tab, cells or row] */
    public array $raw = [];
    public array $google = ['rows' => 0, 'cells' => 0, 'append' => 0, 'headers' => 0];
    /** Throw this many Google calls with $googleError (then answer). */
    public int $googleFails = 0;
    public ?\Throwable $googleError = null;

    protected array $dns = ['api.example.com' => ['93.184.216.34'], 'likha.example.com' => ['93.184.216.40'], 'inside.example.com' => ['10.0.0.7'],
        'localhost' => ['127.0.0.1'], 'meta.example.com' => ['169.254.169.254'], 'mixed.example.com' => ['93.184.216.34', '192.168.1.4']];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
        ]]);
        Schema::table('macro_output', function (Blueprint $t) {
            $t->string('FULL NAME')->nullable();
            $t->text('ADDRESS')->nullable();
            $t->string('ITEM')->nullable();
            $t->string('STATUS')->nullable();
            $t->index('waybill'); // as production (2025_08_04)
        });
        Schema::table('from_jnts', function (Blueprint $t) {
            $t->string('signingtime')->nullable();
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->index();
            $t->string('name', 40)->nullable();
            $t->string('note')->nullable();
            $t->string('phone')->nullable();
            $t->string('api_token')->nullable();
            $t->timestamps();
        });
        Cache::flush();
        $this->page('Page Uno', '1001');
        config(['services.chatbot.replies_enabled' => true]);

        $dns = $this->dns;
        $this->app->instance(WebhookHosts::class, new class($dns) extends WebhookHosts {
            public function __construct(private array $dns)
            {
            }

            public function resolve(string $host): array
            {
                return $this->dns[strtolower($host)] ?? [];
            }
        });
        $test = $this;
        $this->app->instance(ChatbotSheet::class, new class($test) extends ChatbotSheet {
            public function __construct(private $test)
            {
            }

            protected function fetchRows(string $spreadsheetId, string $tab, int $max): array
            {
                $this->test->google['rows']++;
                $this->test->googleTurn();
                if (!isset($this->test->tabs[$tab])) throw new GoogleException('Unable to parse range: ' . $tab, 400);

                return array_slice($this->test->tabs[$tab], 0, $max);
            }

            protected function fetchHeaders(string $spreadsheetId, string $tab): array
            {
                $this->test->google['headers']++;

                return $this->test->tabs[$tab][0] ?? [];
            }

            protected function pushCells(string $spreadsheetId, string $tab, array $cells): void
            {
                $this->test->google['cells']++;
                $this->test->googleTurn();
                $this->test->raw[] = ['cells', $tab, $cells];
                foreach ($cells as $cell => $value) {
                    preg_match('/^([A-Z]+)(\d+)$/', $cell, $m);
                    $col = 0;
                    foreach (str_split($m[1]) as $ch) $col = $col * 26 + (ord($ch) - 64);
                    $this->test->tabs[$tab][(int) $m[2] - 1][$col - 1] = $this->test->shown($value);
                }
            }

            protected function pushAppend(string $spreadsheetId, string $tab, array $row)
            {
                $this->test->google['append']++;
                $this->test->googleTurn();
                $this->test->raw[] = ['append', $tab, $row];
                $this->test->tabs[$tab][] = array_map(fn ($v) => $this->test->shown((string) $v), $row);
                $n = count($this->test->tabs[$tab]);

                return "'" . $tab . "'!A" . $n . ':Z' . $n;
            }
        });
    }

    /** Google's turn: throw while $googleFails is left. */
    public function googleTurn(): void
    {
        if ($this->googleFails > 0 && $this->googleError) {
            $this->googleFails--;
            throw $this->googleError;
        }
    }

    /** What the sheet shows for a USER_ENTERED value: a leading apostrophe makes it text (and is not shown). */
    public function shown(string $v): string
    {
        return str_starts_with($v, "'") ? substr($v, 1) : $v;
    }

    protected function sources(): TableSources
    {
        return app(TableSources::class);
    }

    protected function settings(): TableSettings
    {
        return app(TableSettings::class);
    }

    protected function add(array $in, ?string $key = null): string
    {
        $r = $this->sources()->add($in, $key, null);
        $this->assertNull($r['error'], (string) $r['error']);

        return $r['id'];
    }

    protected function sheetSource(string $tab = 'Orders', string $name = 'Orders sheet'): string
    {
        return $this->add(['name' => $name, 'kind' => 'sheet', 'sheet' => 'https://docs.google.com/spreadsheets/d/' . self::SHEET . '/edit', 'tab' => $tab]);
    }

    protected function tableSource(string $table = 'macro_output', string $name = 'Orders table'): string
    {
        return $this->add(['name' => $name, 'kind' => 'table', 'table' => $table]);
    }

    protected function apiSource(array $over = [], ?string $key = self::KEY): string
    {
        return $this->add($over + ['name' => 'Courier API', 'kind' => 'api', 'url' => 'https://api.example.com/orders?waybill={{value}}', 'method' => 'GET',
            'auth_bearer' => '1', 'rows_path' => 'data', 'fields' => "waybill\nstatus = shipment.status\nname = customer.name\ntags"], $key);
    }

    /** Let a step read and write leads (code read/indexed, name, note, phone). */
    protected function allowLeads(array $read = ['code', 'name', 'note'], array $write = ['code', 'name', 'note']): void
    {
        $this->assertNull($this->settings()->saveTable('leads', $read, $write, null));
    }

    protected function graph(string $type, array $config, array $extraNodes = [], array $extraEdges = []): array
    {
        return FlowGraph::clean(['nodes' => array_merge([['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0], ['id' => 'n2', 'type' => $type, 'x' => 0, 'y' => 0, 'config' => $config]], $extraNodes),
            'edges' => array_merge([['from' => 'n1', 'port' => 'next', 'to' => 'n2']], $extraEdges)]);
    }

    /** One step from Start, for a customer (live unless $test). */
    protected function step(string $type, array $config, string $input = 'hi', bool $test = false, int $psid = self::PSID, ?string $runId = null, ?array $graph = null): FlowRun
    {
        $run = new FlowRun(1, $graph ?? $this->graph($type, $config), 'Page Uno', '1001', [], new CustomerFields(1001, $test ? CustomerFields::TEST_PSID : $psid), null, $input, 'Ana Cruz',
            now('Asia/Manila')->format('Y-m-d H:i'), $test);
        $run->runId = $runId;
        app(FlowEngine::class)->run($run, new TestOutbox());

        return $run;
    }

    /** The step's port and note (the step is n2). @return array{0: ?string, 1: ?string} */
    protected static function out(FlowRun $run, string $node = 'n2'): array
    {
        foreach ($run->path as $p) if ($p['node'] === $node) return [$p['port'], $p['note']];

        return [null, $run->stopped];
    }

    protected function field(string $key, int $psid = self::PSID): ?string
    {
        return (new CustomerFields(1001, $psid))->get($key);
    }

    protected function flow(array $graph, string $name = 'Main'): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => $name, 'graph' => $graph]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(ChatbotPage::class)->link('Page Uno', $flow);

        return $flow->fresh();
    }

    protected function orders(array $rows): void
    {
        foreach ($rows as $r) DB::table('macro_output')->insert($r + ['PAGE' => 'Page Uno']);
    }
}
