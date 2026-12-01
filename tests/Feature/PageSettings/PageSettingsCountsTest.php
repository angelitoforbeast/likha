<?php

namespace Tests\Feature\PageSettings;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Jobs\SyncAllBotcakeCustomersJob;
use App\Models\BotcakeMessage;
use App\Models\BotcakePsid;
use App\Models\BotcakePsidImportRun;
use App\Services\BotcakeCustomerSync;
use App\Services\BotcakeSyncAll;
use App\Services\PageSettings;
use App\Services\PageSettingsGrid;
use Closure;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Once;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 341 (server): page settings opens, polls and plans Sync all without the customer count, and the count has its own
 * request. The standard is the old code, copied in OldPageSettingsGrid.
 */
class PageSettingsCountsTest extends ChatblastTestCase
{
    private const PAGE = '/chatblast/page-settings';
    private const URL = '/chatblast/page-settings/customer-counts';

    protected bool $withCampaigns = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        $this->actingAs($this->user());
    }

    // ---- the data and the old code ----

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function psids(string $page, ?string $pageId, int $n = 1, array $extra = []): void
    {
        static $i = 0;
        for (; $n > 0; $n--) {
            BotcakePsid::create($extra + ($pageId === null ? [] : ['page_id' => $pageId])
                + ['page' => $page, 'fb_name' => 'Customer SECRET ' . ++$i, 'psid' => 'psid-' . $i, 'status' => 'available', 'source' => 'api']);
        }
    }

    private function syncRun(string $page, array $extra = []): BotcakePsidImportRun
    {
        return BotcakePsidImportRun::create($extra + ['status' => 'done', 'source' => 'api', 'page_name' => $page, 'stop_reason' => 'end',
            'read_kind' => 'window', 'start_batch' => 1, 'batches_read' => 3, 'subscribed_newest' => '2026-10-19', 'subscribed_oldest' => '2026-10-17', 'customers_new' => 12]);
    }

    /** Every kind of page that the grid, Ready and the plan tell apart. */
    private function pages(): void
    {
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Page Tres' => '1003', 'Page Sais' => '1006', 'Página Ñ' => '1007', '2026' => '1008'] as $p => $id) $this->page((string) $p, $id);
        $this->page('Page Hindi Pa', '1009', [], false); // Ready needs a real send
        $s = $this->settings();
        $s->set('Page Invalid', 'botcake', 'page_id', '1010');
        $s->set('Page Invalid', 'botcake', 'token', self::TOKEN);
        $s->set('Page Invalid', 'botcake', 'token_status', 'invalid 2026-10-17 08:00', false, null, true);
        $s->set('Page Walang ID', 'sms', 'sender', 'UNO', false, Auth::id());
        BotcakeMessage::create(['page_name' => 'PAGE HINDI PA', 'kind' => 'in_transit', 'status' => 'sent', 'is_test' => false, 'waybill' => 'JT1',
            'queued_at' => '2026-10-20 09:59:00', 'send_date' => '2026-10-20']);
        foreach (['Page Dos' => 3, ' page  dos ' => 1, 'PAGE UNO' => 2, 'Page Orders Lang' => 5, 'Page Hindi Pa' => 2, 'Page Tres' => 2] as $p => $n) {
            for (; $n > 0; $n--) $this->order($p, 'Buyer ' . $n);
        }
        $this->order('Page Luma', 'Buyer', null, null, '2026-08-01'); // outside the 30 days

        $this->syncRun('Page Uno');                                                                              // fresh by date
        $this->syncRun(' PAGE TRES ', ['stop_reason' => 'time', 'batches_read' => 40, 'read_kind' => 'window']);   // resume
        $this->syncRun('Page Sais', ['status' => 'failed', 'stop_reason' => 'error', 'last_error' => 'Botcake: tinanggihan ang token (success:false)']);
        $old = $this->syncRun('Página Ñ');                                                                       // by date, not fresh
        DB::table('botcake_psid_import_runs')->where('id', $old->id)->update(['updated_at' => '2026-10-18 08:00:00', 'created_at' => '2026-10-18 07:00:00']);

        $this->psids('Page Uno', '1001', 2);
        $this->psids(' PAGE UNO ', null, 1);            // no id: by name, also for a page with its own id
        $this->psids('Old name of Dos', '1002', 3);     // counted for the page of its id
        $this->psids('Page Uno', '1002', 1);            // the id comes first, the name second
        $this->psids('Page Walang ID', null, 2);        // no id: by name
        $this->psids('  page walang id', null, 1);
        $this->psids('Page Walang ID', '9999', 4);      // an unknown id and a page with no id: by name
        $this->psids('Page Tres', '9999', 1);           // an unknown id and a page with its own id: left out
        $this->psids('Page Orders Lang', null, 1);
        $this->psids('Hindi nakalista', null, 6);       // not in the grid
        $this->psids('2026', '1008', 2);
        $this->psids('Page Sais', '1006', 2, ['status' => 'inactive']);
        $this->psids('Page Sais', '1006', 2, ['source' => 'sheet']);
        $this->psids('Página Ñ', ' 1007 ', 1);
        $this->psids('Página Ñ', '', 1);                // an empty id is no id
    }

    private function old(): OldPageSettingsGrid
    {
        return app(OldPageSettingsGrid::class);
    }

    /** The old number of each page key, from the old info(). */
    private function oldCounts(array $keys): array
    {
        return array_map(fn ($i) => $i['customers'], (fn () => $this->info($keys))->call($this->old()));
    }

    /** The old grid without its customer numbers: everything else must be the same, with the same order and types. */
    private static function withoutCounts(array $grid): array
    {
        foreach ($grid['rows'] as &$row) {
            self::assertIsInt($row['info']['customers']);
            unset($row['info']['customers']);
        }

        return $grid;
    }

    /** The queries on the rows of botcake_psids while $run works. */
    private function countQueries(Closure $run): array
    {
        $on = true;
        $seen = [];
        DB::listen(function ($q) use (&$on, &$seen) {
            if ($on && preg_match('/["`]botcake_psids["`]/', $q->sql)) $seen[] = $q->sql;
        });
        try {
            $run();
        } finally {
            $on = false;
        }

        return $seen;
    }

    /** Runs $do once, at the moment the count query has just read its rows. */
    private function whileCounting(Closure $do): void
    {
        $done = false;
        DB::listen(function ($q) use (&$done, $do) {
            if ($done || !str_contains($q->sql, 'COUNT(*) as n')) return;
            if (!preg_match('/["`]botcake_psids["`]/', $q->sql)) return;
            $done = true;
            $do();
        });
    }

    private function counts(): array
    {
        return $this->getJson(self::URL)->assertOk()->json('counts');
    }

    /** A cache that fails for what $fails says: [the method, part of its key]. */
    private function brokenCache(array $fails): void
    {
        Cache::extend('broken341', fn () => Cache::repository(new class($fails) extends ArrayStore
        {
            public function __construct(private array $fails)
            {
                parent::__construct();
            }

            private function check(string $method, string $key): void
            {
                foreach ($this->fails as [$m, $part]) {
                    if ($m === $method && str_contains($key, $part)) throw new RuntimeException('SECRET cache down');
                }
            }

            public function get($key)
            {
                $this->check('get', $key);

                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                $this->check('put', $key);

                return parent::put($key, $value, $seconds);
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                $this->check('lock', $name);
                $broken = in_array(['release', 'customers'], $this->fails, true) && str_contains($name, 'customers');

                return $broken ? new class($this, $name, $seconds, $owner) extends ArrayLock
                {
                    public function release()
                    {
                        throw new RuntimeException('SECRET lock store down');
                    }
                } : parent::lock($name, $seconds, $owner);
            }
        }));
        config(['cache.stores.broken341' => ['driver' => 'broken341'], 'cache.default' => 'broken341']);
    }

    // ---- S-341.1 ----

    public function test_S_341_1_1_opening_the_page_never_runs_the_count(): void
    {
        $this->pages();
        foreach (['empty caches', 'filled caches'] as $case) {
            if ($case === 'empty caches') Cache::flush();
            $grid = null;
            $seen = $this->countQueries(function () use (&$grid) { $grid = $this->get(self::PAGE)->assertOk()->viewData('grid'); });

            $this->assertSame([], $seen, $case);
            foreach ($grid['rows'] as $row) $this->assertArrayNotHasKey('customers', $row['info'], 'a number that isn\'t known yet is never sent, not even as 0');
        }
        $this->assertSame([], $this->countQueries(fn () => $this->getJson(self::PAGE . '/grid')->assertOk()), 'nor does the full grid as JSON');
    }

    public function test_S_341_1_2_everything_else_is_the_same_as_the_old_grid(): void
    {
        $this->pages();
        foreach (['empty caches', 'filled caches'] as $case) {
            if ($case === 'empty caches') Cache::flush();
            $old = $this->old()->build();
            if ($case === 'empty caches') Cache::flush();
            $new = $this->get(self::PAGE)->assertOk()->viewData('grid');

            $this->assertSame(self::withoutCounts($old), $new, $case);
            $this->assertSame(json_encode(self::withoutCounts($old)), json_encode($this->getJson(self::PAGE . '/grid')->json()), $case . ' (as JSON)');
        }
        // The data really has what is compared.
        $rows = array_column($old['rows'], null, 'key');
        $this->assertSame('Page Orders Lang', $old['rows'][0]['name'], 'most orders first');
        $this->assertSame(4, $rows['page dos']['info']['orders']);
        $this->assertSame('2026-10-20 09:59:00', $rows['page hindi pa']['info']['last_send']);
        $this->assertTrue($rows['page sais']['info']['last_sync']['failed']);
        $kinds = array_map(fn ($r) => $r['info']['next']['kind'], $rows);
        foreach (['fresh', 'continue', 'by_date', 'window', 'invalid', 'missing'] as $kind) $this->assertContains($kind, $kinds);
    }

    // ---- S-341.3 ----

    public function test_S_341_3_1_the_counts_are_the_old_numbers_for_every_page(): void
    {
        $this->pages();
        $counts = $this->counts();

        $keys = array_column($this->old()->build()['rows'], 'key');
        $old = $this->oldCounts([...$keys, 'hindi nakalista', 'old name of dos', 'page luma']);
        foreach ($old as $pk => $n) $this->assertSame($n, $counts[$pk] ?? 0, 'page ' . $pk);
        $this->assertSame([3, 4, 7, 0, 2, 2, 0], array_map(fn ($pk) => $old[$pk],
            ['page uno', 'page dos', 'page walang id', 'page tres', 'página ñ', '2026', 'page sais']), 'the old rules, as numbers');
    }

    public function test_S_341_3_1_made_up_pages_names_ids_and_rows_give_the_old_numbers(): void
    {
        mt_srand(341);
        $spell = fn (string $n) => [$n, ' ' . $n, $n . '  ', strtoupper($n), strtolower($n), str_replace(' ', '  ', $n)][mt_rand(0, 5)];
        $total = 0;
        for ($round = 0; $round < 12; $round++) {
            DB::table('page_settings')->delete();
            BotcakePsid::query()->delete();
            Cache::flush();
            Once::flush();
            $names = array_map(fn ($i) => 'Page ' . chr(65 + $i) . ' X', range(0, 7));
            foreach ($names as $i => $name) {
                $this->settings()->set($spell($name), 'sms', 'sender', 'S' . $i);
                if (mt_rand(0, 2)) $this->settings()->set($spell($name), 'botcake', 'page_id', (string) mt_rand(1, 6)); // two pages may share an id
            }
            for ($i = 0; $i < 40; $i++) {
                $this->psids($spell($names[mt_rand(0, 7)]), [null, null, '', ' 3 ', (string) mt_rand(1, 9)][mt_rand(0, 4)], 1,
                    ['status' => ['available', 'available', 'available', 'matched'][mt_rand(0, 3)], 'source' => ['api', 'api', 'api', 'sheet'][mt_rand(0, 3)]]);
            }
            $old = $this->oldCounts(array_column($this->old()->build()['rows'], 'key'));
            $counts = $this->counts();
            foreach ($old as $pk => $n) $this->assertSame($n, $counts[$pk] ?? 0, "round $round, page $pk");
            $total += array_sum($old);
        }
        $this->assertGreaterThan(100, $total);
    }

    public function test_S_341_3_2_a_page_or_a_page_id_saved_while_the_count_runs_is_used(): void
    {
        $this->pages();
        Cache::flush();
        $this->whileCounting(function () {
            $this->settings()->set('Bagong Page', 'botcake', 'page_id', '9999');    // the unknown id is now a page
            $this->settings()->set('Hindi nakalista', 'sms', 'sender', 'X');        // a new row of the grid
            $this->settings()->set('Page Walang ID', 'botcake', 'page_id', '5555'); // has its own id now
        });
        $counts = $this->counts();

        $keys = array_column($this->old()->build()['rows'], 'key');
        $this->assertContains('bagong page', $keys);
        foreach ($this->oldCounts($keys) as $pk => $n) $this->assertSame($n, $counts[$pk] ?? 0, 'page ' . $pk);
        $this->assertSame([5, 6], [$counts['bagong page'], $counts['hindi nakalista']]);
    }

    public function test_S_341_3_2_a_page_id_saved_after_the_count_is_used_by_the_next_answer_without_another_count(): void
    {
        $this->pages();
        $this->assertSame(7, $this->counts()['page walang id']);
        $this->settings()->set('Bagong Page', 'botcake', 'page_id', '9999');

        $counts = null;
        $this->assertSame([], $this->countQueries(function () use (&$counts) { $counts = $this->counts(); }));
        foreach ($this->oldCounts(array_column($this->old()->build()['rows'], 'key')) as $pk => $n) $this->assertSame($n, $counts[$pk] ?? 0, 'page ' . $pk);
        $this->assertSame([5, 3], [$counts['bagong page'], $counts['page walang id']]);
    }

    public function test_S_341_3_3_without_the_page_id_column_the_counts_go_by_name(): void
    {
        $this->pages();
        $before = $this->counts();
        (require base_path('database/migrations/2026_11_18_100000_add_page_id_to_botcake_psids.php'))->down();
        Once::flush();
        $this->psids('Page Walang ID', null, 1);

        $counts = $this->counts(); // the result from when the column was there isn't used
        $this->assertNotSame($before, $counts);
        foreach ($this->oldCounts([...array_column($this->old()->build()['rows'], 'key'), 'old name of dos']) as $pk => $n) $this->assertSame($n, $counts[$pk] ?? 0, 'page ' . $pk);
        $this->assertSame([4, 3, 8], [$counts['page uno'], $counts['old name of dos'], $counts['page walang id']]);
    }

    // ---- S-341.4 ----

    public function test_S_341_4_1_a_second_request_during_the_count_is_pending_and_starts_no_second_count(): void
    {
        $this->pages();
        Cache::flush();
        $during = [];
        $first = null;
        $seen = $this->countQueries(function () use (&$during, &$first) {
            $this->whileCounting(function () use (&$during) {
                for ($i = 0; $i < 3; $i++) $during[] = app(PageSettingsGrid::class)->customers();
            });
            $first = $this->counts();
        });
        $this->assertSame([['status' => 'pending']], array_values(array_unique($during, SORT_REGULAR)));
        $this->assertCount(3, $during);
        $this->assertCount(1, array_filter($seen, fn ($sql) => str_contains($sql, 'COUNT(*)')));
        $this->assertSame([], $this->countQueries(fn () => $this->assertSame($first, $this->counts())), 'the next requests use its result');
    }

    public function test_S_341_4_1_pending_answers_202_at_once_and_a_result_is_used_for_10_minutes_from_the_start_of_its_query(): void
    {
        $this->pages();
        $lock = Cache::lock('page-settings-grid:customers:lock', 60);
        $this->assertTrue($lock->get());
        $this->assertSame([], $this->countQueries(fn () => $this->getJson(self::URL)->assertStatus(202)->assertExactJson(['pending' => true])));
        $lock->release();

        $this->whileCounting(fn () => $this->travel(50)->seconds()); // a slow count
        $counts = $this->counts(); // started at 10:00:00
        $this->psids('Page Uno', '1001', 1);

        $this->travelTo('2026-10-20 10:09:59');
        $this->assertSame($counts, $this->counts());
        $this->travelTo('2026-10-20 10:10:00');
        $this->assertSame($counts['page uno'] + 1, $this->counts()['page uno']);
    }

    public static function failures(): array
    {
        return [
            'reading the result' => [['get', 'page-settings-grid:customers']], 'taking the lock' => [['lock', 'customers']],
            'the page map' => [['get', 'botcake-chats:page-map']],
        ];
    }

    #[DataProvider('failures')]
    public function test_S_341_4_2_a_failed_cache_lock_or_map_gives_503_and_never_zeros(array $fails): void
    {
        $this->pages();
        $this->brokenCache([$fails]);
        Exceptions::fake();

        $ran = $this->countQueries(function () {
            $res = $this->getJson(self::URL)->assertStatus(503);
            $this->assertSame(['error'], array_keys($res->json()));
            $this->assertStringNotContainsString('SECRET', $res->getContent());
        });
        if ($fails[0] === 'lock' || $fails[1] === 'page-settings-grid:customers') $this->assertSame([], array_filter($ran, fn ($q) => str_contains($q, 'COUNT(*)')), 'nothing is counted without the lock');
        Exceptions::assertReported(RuntimeException::class);
        $this->get(self::PAGE)->assertOk(); // the page doesn't need any of them
    }

    public static function lateFailures(): array
    {
        return ['saving the result' => [['put', 'page-settings-grid:customers']], 'releasing the lock' => [['release', 'customers']]];
    }

    #[DataProvider('lateFailures')]
    public function test_S_341_4_2_a_count_that_worked_is_sent_even_if_saving_or_releasing_fails(array $fails): void
    {
        $this->pages();
        $right = $this->counts();
        $this->brokenCache([$fails]);
        Exceptions::fake();

        $this->assertSame($right, $this->counts());
        Exceptions::assertReported(RuntimeException::class);
        $this->get(self::PAGE)->assertOk();
    }

    public function test_S_341_4_2_a_failed_query_is_never_stored_and_isnt_run_again_for_15_seconds(): void
    {
        $this->pages();
        Exceptions::fake();
        Schema::rename('botcake_psids', 'away');
        $this->getJson(self::URL)->assertStatus(503)->assertExactJson(['error' => 'The customer counts are not available.']);
        $this->get(self::PAGE)->assertOk();
        Schema::rename('away', 'botcake_psids');
        Once::flush(); // a request remembers if the column exists, but this test is one process

        $this->travel(14)->seconds();
        $this->assertSame([], $this->countQueries(fn () => $this->getJson(self::URL)->assertStatus(503)), 'the tabs that wait don\'t run it again one after another');
        $this->travel(1)->seconds();
        $this->assertSame(3, $this->counts()['page uno']);
        Exceptions::assertReportedCount(1);
    }

    public function test_S_341_4_3_a_held_lock_never_holds_back_the_page_and_ends_by_itself(): void
    {
        $this->pages();
        $names = new \ArrayObject;
        Cache::extend('seen341', fn () => Cache::repository(new class($names) extends ArrayStore
        {
            public function __construct(private \ArrayObject $names)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                $this->names[] = $name;

                return parent::lock($name, $seconds, $owner);
            }
        }));
        config(['cache.stores.seen341' => ['driver' => 'seen341'], 'cache.default' => 'seen341']);
        $this->assertTrue(Cache::lock('page-settings-grid:customers:lock', 180)->get()); // its process died
        $names->exchangeArray([]);

        $this->get(self::PAGE)->assertOk();
        $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 09:00:00'))->assertOk();
        $this->assertSame([], array_filter((array) $names, fn ($n) => str_contains($n, 'customers:lock')), 'the page and the poll never try this lock');

        $this->getJson(self::URL)->assertStatus(202);
        $this->travel(181)->seconds();
        $this->assertSame(3, $this->counts()['page uno']);
    }

    public function test_S_341_4_3_the_lock_of_the_count_lasts_180_seconds(): void
    {
        $this->pages();
        $during = null;
        $this->whileCounting(function () use (&$during) {
            $this->travel(179)->seconds();
            $during = app(PageSettingsGrid::class)->customers();
        });
        $this->assertSame(3, $this->counts()['page uno']);
        $this->assertSame(['status' => 'pending'], $during);
    }

    // ---- S-341.5 ----

    public function test_S_341_5_1_the_request_refuses_whoever_the_page_refuses(): void
    {
        $this->pages();
        $this->assertSame(
            array_values(array_filter(Route::getRoutes()->getByName('page-settings.index')->gatherMiddleware(), 'is_string')),
            array_values(array_filter(Route::getRoutes()->getByName('page-settings.customer-counts')->gatherMiddleware(), fn ($m) => is_string($m) && !str_starts_with($m, 'throttle:'))),
        );
        $seen = $this->countQueries(function () {
            // A role without access.
            $this->actingAs($this->user('Marketing', 'mkt@example.test'));
            $this->get(self::PAGE)->assertNotFound();
            $this->getJson(self::URL)->assertNotFound();

            // An address that isn't allowed.
            Schema::create('allowed_ips', function (Blueprint $t) { $t->id(); $t->string('ip_address'); $t->timestamps(); });
            $this->withMiddleware(AllowedIpMiddleware::class);
            $from = ['REMOTE_ADDR' => '203.0.113.9'];
            $this->withServerVariables($from)->get(self::PAGE)->assertForbidden();
            $this->withServerVariables($from)->getJson(self::URL)->assertForbidden();

            // Signed out.
            Auth::logout();
            $this->getJson(self::PAGE)->assertUnauthorized();
            $this->getJson(self::URL)->assertUnauthorized();
            $this->get(self::URL)->assertRedirect($this->get(self::PAGE)->headers->get('Location'));
        });
        $this->assertSame([], $seen);
    }

    public function test_S_341_5_2_the_answer_has_only_page_keys_and_numbers_and_ignores_the_input(): void
    {
        $this->assertSame('{"counts":{}}', $this->getJson(self::URL)->assertOk()->getContent(), 'no customers: an empty map, not a list');
        Cache::flush();
        $this->psids('0', null, 1);
        $this->psids('1', null, 2);
        $this->assertSame('{"counts":{"0":1,"1":2}}', $this->getJson(self::URL)->assertOk()->getContent(), 'page names that are numbers are keys, not positions');
        BotcakePsid::query()->delete();
        Cache::flush();

        $this->pages();
        $res = $this->getJson(self::URL)->assertOk();
        $this->assertSame(['counts'], array_keys($res->json()));
        foreach ($res->json('counts') as $n) $this->assertIsInt($n);
        foreach (['SECRET', 'psid-', self::TOKEN, '1001', '5501'] as $never) $this->assertStringNotContainsString($never, $res->getContent());
        $this->assertStringNotContainsString('SECRET', serialize(Cache::get('page-settings-grid:customers:id')));

        $this->assertSame([], $this->countQueries(fn () => $this->assertSame($res->getContent(),
            $this->getJson(self::URL . '?pages[]=x&page_name=y&since[]=1&refresh=1&key=page-settings')->assertOk()->getContent())));
    }

    // ---- S-341.6 (the poll on the server; the page is in PageSettingsScreenTest) ----

    public function test_S_341_6_3_a_poll_after_a_sync_has_the_sync_and_next_sync_but_no_count(): void
    {
        $this->pages();
        $since = '2026-10-20 09:59:00';
        $old = $this->old()->changes(Carbon::parse($since));
        foreach ($old['info'] as &$info) {
            $this->assertIsInt($info['customers']);
            unset($info['customers']);
        }
        unset($info);
        $new = null;
        $seen = $this->countQueries(function () use (&$new, $since) { $new = $this->getJson(self::PAGE . '/grid?since=' . urlencode($since))->assertOk()->json(); });

        $this->assertSame([], $seen);
        $this->assertSame(json_decode(json_encode($old), true), $new);
        $this->assertSame('fresh', $new['info']['page uno']['next']['kind']);
        $this->assertSame(12, $new['info']['page uno']['last_sync']['new']);
    }

    // ---- S-341.8 (amendment 1): a missing route, the address and the limit ----

    public function test_S_341_8_1_the_page_opens_when_the_new_route_is_not_loaded(): void
    {
        $this->pages();
        $with = $this->get(self::PAGE)->assertOk()->getContent();
        $routes = new RouteCollection;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getName() !== 'page-settings.customer-counts') $routes->add($route);
        }
        $this->assertCount(count(Route::getRoutes()->getRoutes()) - 1, $routes->getRoutes());
        Route::setRoutes($routes);
        $this->assertFalse(Route::has('page-settings.customer-counts'));

        $without = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertSame(self::countsUrl($with), self::countsUrl($without), 'the page still asks at the same address');
        $this->getJson(self::URL)->assertNotFound();
        $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 09:59:00'))->assertOk();
        $this->postJson(self::PAGE . '/cell', ['page_name' => 'Page Uno', 'provider' => 'sms', 'key' => 'sender', 'value' => 'X'])->assertOk()->assertJsonPath('status', 'created');
    }

    public static function roots(): array
    {
        return [
            'this host' => ['http://localhost', ''], 'another host and port' => ['http://other.example:8080', ''], 'https' => ['https://other.example', ''],
            'a subfolder' => ['http://other.example', '/likha'], 'subfolders named grid' => ['https://other.example', '/grid/chatblast/page-settings/grid'],
        ];
    }

    #[DataProvider('roots')]
    public function test_S_341_8_2_the_address_is_exactly_the_address_of_the_new_route(string $host, string $folder): void
    {
        $html = $this->call('GET', $host . $folder . self::PAGE, [], [], [], ['SCRIPT_FILENAME' => '/app/public/index.php', 'SCRIPT_NAME' => $folder . '/index.php', 'PHP_SELF' => $folder . '/index.php'])
            ->assertOk()->getContent();

        $this->assertSame($host . $folder . self::URL, self::countsUrl($html));
        $this->assertSame(route('page-settings.customer-counts'), self::countsUrl($html), 'the route says the same for this request');
    }

    public function test_S_341_8_2_the_address_is_right_with_a_forced_address_too(): void
    {
        URL::forceRootUrl('https://forced.example/sub/grid');
        URL::forceScheme('https'); // as AppServiceProvider can do
        $url = self::countsUrl($this->get('http://localhost' . self::PAGE)->assertOk()->getContent());
        $this->assertSame('https://forced.example/sub/grid' . self::URL, $url);
        $this->assertSame(route('page-settings.customer-counts'), $url);
    }

    private static function countsUrl(string $html): string
    {
        self::assertSame(1, preg_match_all('/ data-counts-url="([^"]*)"/', $html, $m));

        return html_entity_decode($m[1][0]);
    }

    public function test_S_341_8_3_the_61st_request_in_a_minute_by_one_user_gets_429_and_the_grid_does_not_use_up_the_limit(): void
    {
        $this->pages();
        $this->counts(); // 1
        for ($i = 0; $i < 70; $i++) $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 09:59:59'))->assertOk();
        $this->getJson(self::PAGE . '/grid')->assertOk();
        for ($i = 2; $i <= 60; $i++) $this->getJson(self::URL)->assertOk();
        $this->assertSame([], $this->countQueries(fn () => $this->getJson(self::URL)->assertStatus(429)));

        $this->get(self::PAGE)->assertOk();
        $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 09:59:59'))->assertOk();
        $me = Auth::user();
        $this->actingAs($this->user('CEO', 'ceo2@example.test'));
        $this->getJson(self::URL)->assertOk(); // another person has their own limit
        $this->actingAs($me);
        $this->travel(59)->seconds();
        $this->getJson(self::URL)->assertStatus(429);
        $this->travel(2)->seconds();
        $this->getJson(self::URL)->assertOk();
    }

    // ---- S-341.7 ----

    public function test_S_341_7_1_sync_all_plans_the_old_pages_in_the_old_order_without_the_count(): void
    {
        $this->pages();
        // The old plannedPages(), with the old grid.
        $sync = app(BotcakeCustomerSync::class);
        $botcake = collect($sync->pages())->keyBy(fn ($p) => $this->settings()->pageKey($p));
        $rows = collect($this->old()->build()['rows']);
        $pages = $rows->filter(fn ($r) => isset($botcake[$r['key']]) && in_array($r['info']['next']['kind'] ?? null, ['window', 'continue', 'by_date'], true))
            ->map(fn ($r) => $botcake[$r['key']])->values()->all();
        $skipped = $rows->where('info.next.kind', 'fresh')->count();
        $this->assertSame(['Page Dos', 'Page Hindi Pa', 'Page Tres'], array_slice($pages, 0, 3), 'the pages with orders come first');
        $this->assertGreaterThan(4, count($pages));
        $this->assertSame(1, $skipped);

        foreach (['filled caches', 'empty caches'] as $case) {
            if ($case === 'empty caches') Cache::flush();
            $this->assertSame([], $this->countQueries(function () use ($pages, $skipped) {
                $this->assertSame([$pages, $skipped], (fn () => $this->plannedPages())->call(app(BotcakeSyncAll::class)));
            }), $case);
        }

        Queue::fake();
        $this->assertSame([], $this->countQueries(fn () => $this->postJson(self::PAGE . '/sync-all')->assertOk()->assertJsonPath('status', 'started')));
        $run = BotcakePsidImportRun::where('source', BotcakeSyncAll::SOURCE)->sole();
        $this->assertSame([$pages, $skipped], [$run->sync_state['pages'], $run->sync_state['skipped']]);
        Queue::assertPushed(SyncAllBotcakeCustomersJob::class, 1);
    }
}
