<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeMessage;
use App\Services\Chatblast;
use App\Support\Company;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../Company/368b/A/TwoCompanies.php';

/**
 * Spec 402: Chatblast's reads of a sequence's unsent rows (skipStale, the "requires On Delivery" check) go through the
 * (kind, status, is_test) index, one (kind, status) pair at a time, and return the same rows per company as the one
 * query of before. Shop L is likha (the server's default), Shop I is incepxion.
 */
class BotcakeKindStatusIndexTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const FILE = 'database/migrations/later/2026_12_16_402000_add_kind_status_index_to_botcake_messages.php';
    private const INDEX = 'botcake_messages_kind_status_test_index';
    private const ASKED = ['ready', 'no_psid', 'no_config', 'failed', 'field_mismatch']; // UNSENT without 'skipped', as both callers ask

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        // The company column of chatblast_campaigns (368c), as ChatblastKindCompanyTest.
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
            'database/migrations/2026_12_11_368210_widen_chatblast_campaigns_kind_unique.php',
        ]]);
        $this->travelTo('2026-10-18 09:00:00');
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    private function indexes(): array
    {
        return collect(Schema::getIndexes('botcake_messages'))->mapWithKeys(fn ($i) => [strtolower($i['name']) => $i['columns']])->all();
    }

    /**
     * Rows of every kind, status, test flag and page spelling (both companies, other case and spaces, an empty page,
     * a page of no company), and 1,100 more of one pair per company so the chunks (500) continue by id.
     */
    private function seedRows(): void
    {
        $pages = ['Shop L', ' shop l ', 'SHOP I', 'Shop I', '', 'Nobody Page'];
        $rows = [];
        $n = 0;
        foreach (['delivering', 'in_transit', 'other'] as $kind) {
            foreach ([...self::ASKED, 'skipped', 'sent', 'queued'] as $status) {
                foreach ([false, true] as $test) {
                    foreach ($pages as $page) $rows[] = $this->row($page, 'WB' . ++$n, $kind, $status, $test);
                }
            }
        }
        // Interleaved by id: the two companies' rows of one pair alternate.
        for ($i = 0; $i < 1100; $i++) $rows[] = $this->row($i % 2 ? 'Shop I' : 'Shop L', 'BULK' . $i, 'delivering', $i % 3 ? 'ready' : 'no_psid', false);
        shuffle($rows); // the statuses in no particular id order
        foreach (array_chunk($rows, 200) as $chunk) DB::table('botcake_messages')->insert($chunk);
    }

    private function row(string $page, string $waybill, string $kind, string $status, bool $test): array
    {
        return ['page_name' => $page, 'waybill' => $waybill, 'kind' => $kind, 'day' => 1, 'status' => $status, 'is_test' => $test,
            'attempts' => 0, 'created_at' => now(), 'updated_at' => now()];
    }

    /** Today's query (before spec 402), as both callers wrote it: the ids in id order. */
    private function before(array $kinds, string $co): array
    {
        return Company::as($co, fn () => Company::scope(BotcakeMessage::whereIn('kind', $kinds), 'page_name')->where('is_test', false)
            ->whereIn('status', self::ASKED)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /** The spec 402 reads: every row eachUnsent() hands over (each once), sorted by id. */
    private function after(array $kinds, string $co): array
    {
        return Company::as($co, function () use ($kinds) {
            $ids = [];
            app(Chatblast::class)->eachUnsent($kinds, self::ASKED, ['id'], function ($rows) use (&$ids) {
                foreach ($rows as $r) $ids[] = (int) $r->id;
            });
            $this->assertSame(count($ids), count(array_unique($ids)), 'a row handed over twice');
            sort($ids);

            return $ids;
        });
    }

    private function assertSameRows(string $label): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            foreach ([['delivering'], ['delivering', 'in_transit'], ['in_transit']] as $kinds) {
                $before = $this->before($kinds, $co);
                $this->assertSame($before, $this->after($kinds, $co), "$label: $co, " . implode('+', $kinds));
            }
        }
    }

    public function test_S_402_1_each_company_gets_the_same_rows_as_before(): void
    {
        $this->twoCompanies();
        $this->seedRows();
        $this->migration()->up();

        $this->assertSameRows('two companies');
        // The rows really differ per company, and the chunks went past 500.
        $l = $this->after(['delivering'], 'likha');
        $i = $this->after(['delivering'], 'incepxion');
        $this->assertSame([], array_intersect($l, $i));
        $this->assertGreaterThan(500, count($l));
        $this->assertGreaterThan(500, count($i));
        $pages = fn (array $ids) => BotcakeMessage::whereIn('id', $ids)->distinct()->orderBy('page_name')->pluck('page_name')->all();
        $this->assertSame(['', ' shop l ', 'Shop L'], $pages($l), 'likha: its spellings and the empty page');
        $this->assertSame(['SHOP I', 'Shop I'], $pages($i));
    }

    public function test_S_402_1_one_active_company_and_one_company_get_the_same_rows_as_before(): void
    {
        $this->seedRows();
        foreach (['likha', 'incepxion'] as $co) {
            $this->assertSame($this->before(['delivering', 'in_transit'], $co), $this->after(['delivering', 'in_transit'], $co), "one company: $co");
        }

        $this->twoCompanies();
        $this->deactivate('incepxion');
        $this->assertSameRows('one active company');
        $this->assertNotContains('Nobody Page', BotcakeMessage::whereIn('id', $this->after(['delivering'], 'incepxion'))->pluck('page_name')->all());
    }

    public function test_S_402_1_the_build_skips_only_the_company_s_own_stale_rows(): void
    {
        $this->twoCompanies();
        $this->migration()->up();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        // No order and no J&T status: stale for skipStale of the company's own delivering sequence.
        $theirs = BotcakeMessage::create($this->row('Shop I', 'WB-I', 'delivering', 'no_psid', false));
        $mine = BotcakeMessage::create($this->row('Shop L', 'WB-L', 'delivering', 'no_psid', false));
        $test = BotcakeMessage::create($this->row('Shop L', 'WB-T', 'delivering', 'ready', true));

        Company::as('likha', fn () => app(Chatblast::class)->build());

        $this->assertSame('skipped', $mine->fresh()->status);
        $this->assertSame('no_psid', $theirs->fresh()->status);
        $this->assertSame('ready', $test->fresh()->status, 'test rows are not read');
    }

    public function test_S_402_2_kind_and_status_lead_and_the_company_filter_only_follows(): void
    {
        $this->twoCompanies();
        $sql = Company::as('incepxion', fn () => app(Chatblast::class)->unsentOf('delivering', 'ready')->toSql());

        $this->assertStringStartsWith('select * from "botcake_messages" where "kind" = ? and "status" = ? and "is_test" = ? and LOWER(TRIM(COALESCE(page_name,\'\'))) in (', $sql);
        $this->assertDoesNotMatchRegularExpression('/\w+\([^)]*\b(kind|status|is_test)\b/i', $sql, 'no function on an index column');

        // The build's reads of unsent rows by kind: the pair shape only, never the old kind + status IN read.
        $this->campaignOnDelivery();
        DB::enableQueryLog();
        Company::as('incepxion', fn () => app(Chatblast::class)->build());
        $reads = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'from "botcake_messages" where "kind"')));
        $pairs = array_filter($reads, fn ($q) => str_contains($q, 'where "kind" = ? and "status" = ? and "is_test" = ? and LOWER('));
        $this->assertCount(count(self::ASKED) * 2, $pairs, 'skipStale and the On Delivery check: one read per status');
        foreach ($reads as $q) $this->assertStringNotContainsString('"kind" in (?) and LOWER(', $q);
    }

    public function test_S_402_2_mysql_names_the_index_only_when_it_exists(): void
    {
        $conn = new MySqlConnection(fn () => null, 'likha', '', ['driver' => 'mysql']);
        $q = fn () => $conn->table('botcake_messages')->where('kind', 'delivering')->where('status', 'ready')->where('is_test', false);
        $chatblast = app(Chatblast::class);
        $known = new \ReflectionProperty(Chatblast::class, 'kindStatusIndex');

        $known->setValue($chatblast, true);
        $this->assertSame('select * from `botcake_messages` force index (' . self::INDEX . ') where `kind` = ? and `status` = ? and `is_test` = ?', $chatblast->byKindStatus($q())->toSql());

        $known->setValue($chatblast, false);
        $this->assertSame('select * from `botcake_messages` where `kind` = ? and `status` = ? and `is_test` = ?', $chatblast->byKindStatus($q())->toSql());

        // SQLite (here): never a hint, index or not.
        $this->migration()->up();
        $this->assertStringNotContainsString('index', app(Chatblast::class)->unsentOf('delivering', 'ready')->toSql());
    }

    public function test_S_402_2_the_pair_read_uses_the_index_in_id_order(): void
    {
        $this->twoCompanies();
        $this->seedRows();
        $this->migration()->up();
        $q = Company::as('incepxion', fn () => app(Chatblast::class)->unsentOf('delivering', 'ready')->select('id', 'waybill')->where('id', '>', 10)->orderBy('id')->limit(500));
        $plan = implode("\n", array_map(fn ($r) => $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $q->toSql(), $q->getBindings())));

        $this->assertStringContainsString('USING INDEX ' . self::INDEX . ' (kind=? AND status=? AND is_test=?', $plan);
        $this->assertStringNotContainsString('TEMP B-TREE', $plan, 'no sort: the index gives id order');
    }

    public function test_S_402_3_the_index_builds_online_and_reruns_safely(): void
    {
        $m = $this->migration();
        $this->assertSame('CREATE INDEX `' . self::INDEX . '` ON `botcake_messages` (`kind`, `status`, `is_test`) ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $this->assertStringContainsString('SET SESSION lock_wait_timeout = 5', file_get_contents(base_path(self::FILE)));
        $this->assertArrayNotHasKey(self::INDEX, $this->indexes());

        $m->up();
        $m->up(); // rerun: skipped
        $this->assertSame(['kind', 'status', 'is_test'], $this->indexes()[self::INDEX]);

        $m->down();
        $this->assertArrayNotHasKey(self::INDEX, $this->indexes());

        // The same columns under another name (added by hand): nothing added.
        DB::statement('CREATE INDEX by_hand_kind_status ON botcake_messages (kind, status, is_test)');
        $m->up();
        $this->assertArrayNotHasKey(self::INDEX, $this->indexes());
        $m->down(); // drops only its own name
        $this->assertArrayHasKey('by_hand_kind_status', $this->indexes());
    }

    public function test_S_402_3_the_index_is_not_in_the_plain_migrate_folder(): void
    {
        $this->assertSame([], glob(base_path('database/migrations/*402000*')));
    }

    /** incepxion's own delivering sequence with "requires On Delivery" (the seeded one is likha's). */
    private function campaignOnDelivery(): void
    {
        Company::as('incepxion', fn () => \App\Models\ChatblastCampaign::create([
            'kind' => 'delivering', 'name' => 'Seq delivering incepxion', 'statuses' => ['Delivering'], 'pages' => null, 'window_days' => 10,
            'days' => [['Hi {name}']], 'requires_on_delivery' => true, 'mode' => 'manual', 'active' => true,
        ]));
    }
}
